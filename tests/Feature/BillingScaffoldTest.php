<?php

namespace Tests\Feature;

use App\Models\BrokerAccount;
use App\Models\User;
use App\Pipstream\Billing\BillingService;
use App\Pipstream\Billing\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** BILLING_ENABLED flag, provider webhooks (signature, idempotency, ordering, retries), entitlements, admin plans and trials. */
class BillingScaffoldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pipstream.geo_provider' => '', 'pipstream.fx_url' => '']);
        Cache::flush();
    }

    private function hook(array $event, ?string $sig = null, string $path = '/webhooks/billing/paystack')
    {
        $body = json_encode($event);

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig ?? hash_hmac('sha512', $body, 'sk_test_secret')], $body);
    }

    private function charge(User $u, string $ref, string $at = '2026-12-14T10:00:00Z', string $event = 'charge.success'): array
    {
        return ['event' => $event, 'data' => ['id' => crc32($ref.$event), 'reference' => $ref, 'amount' => 1900, 'currency' => 'USD', 'paid_at' => $at,
            'metadata' => ['user_id' => $u->id, 'plan_id' => 'pro']]];
    }

    public function test_with_billing_off_nothing_is_charged_and_webhooks_wait(): void
    {
        config(['billing.enabled' => false]);
        $u = $this->customer();
        $this->actingAs($u)->getJson('/api/v1/billing')->assertOk()
            ->assertJsonPath('billing_enabled', false)->assertJsonPath('can_pay', false)->assertJsonPath('early_access', true);
        $this->postJson('/api/v1/billing/checkout', ['plan' => 'pro'])->assertStatus(503);
        $this->getJson('/api/v1/pricing')->assertJsonPath('early_access', true);

        // a verified webhook is kept, not applied
        $this->hook($this->charge($u, 'pay_held'))->assertOk()->assertJsonPath('outcome', 'held');
        $this->assertSame('trialing', $u->billing()->value('status'));
        $this->assertSame(0, DB::table('invoices')->count());
        $this->artisan('pipstream:billing-retry')->assertSuccessful();
        $this->assertSame('pending', DB::table('billing_events')->value('status'));

        // billing switched on later: the held payment is applied once
        config(['billing.enabled' => true]);
        $this->artisan('pipstream:billing-retry')->assertSuccessful();
        $this->artisan('pipstream:billing-retry')->assertSuccessful();
        $this->assertSame('processed', DB::table('billing_events')->value('status'));
        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertDatabaseHas('billing_subscriptions', ['user_id' => $u->id, 'plan_id' => 'pro', 'status' => 'active']);
    }

    public function test_webhook_signature_provider_and_duplicate_events(): void
    {
        $u = $this->customer();
        $this->hook($this->charge($u, 'pay_1'), 'forged')->assertUnauthorized();
        $this->hook($this->charge($u, 'pay_1'), null, '/webhooks/billing/paddle')->assertNotFound(); // no such provider set up
        $this->assertSame(0, DB::table('billing_events')->count());

        $this->hook($this->charge($u, 'pay_1'))->assertOk()->assertJsonPath('outcome', 'processed');
        $this->hook($this->charge($u, 'pay_1'))->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->hook($this->charge($u, 'pay_1'), null, '/webhooks/paystack')->assertOk()->assertJsonPath('outcome', 'duplicate'); // old address, same handler
        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame(1, DB::table('billing_events')->count());
        $this->assertTrue(DB::table('audit_log')->where('action', 'billing_webhook_rejected')->exists());
        $this->assertTrue(app(Entitlements::class)->allows($u, 'live'));

        // an event we don't act on is stored as ignored
        $this->hook(['event' => 'transfer.success', 'data' => ['id' => 9]])->assertOk()->assertJsonPath('outcome', 'ignored');
    }

    public function test_returning_from_checkout_grants_nothing(): void
    {
        $u = $this->customer();
        $this->actingAs($u)->get('/app/billing?returned=1')->assertOk();
        $this->getJson('/api/v1/billing')->assertJsonPath('current.plan', 'trial');
        $this->assertFalse(app(Entitlements::class)->allows($u, 'live'));
    }

    public function test_failed_payment_grace_out_of_order_events_and_expiry(): void
    {
        config(['billing.grace_days' => 3]);
        $u = $this->customer();
        $this->hook($this->charge($u, 'pay_a', '2026-12-14T10:00:00Z'))->assertOk();
        // a failure that happened before the success arrives late: ignored
        $this->hook($this->charge($u, 'pay_old', '2026-12-13T10:00:00Z', 'charge.failed'))->assertOk();
        $this->assertSame('active', $u->billing()->value('status'));

        // a newer failure: past due, paid features kept for the grace period
        $this->hook($this->charge($u, 'pay_b', now()->addMinute()->toIso8601String(), 'charge.failed'))->assertOk();
        $e = app(Entitlements::class)->for($u);
        $this->assertSame('grace', $e['state']);
        $this->assertTrue($e['limits']['live']);

        // grace over: the sweep expires the plan, and open trades are not touched
        $acct = BrokerAccount::where('user_id', $u->id)->where('connector', 'paper')->value('id');
        DB::table('positions')->insert(['id' => 'pos_open', 'user_id' => $u->id, 'broker_account_id' => $acct, 'channel_id' => 'c',
            'source_message_id' => 1, 'signal_id' => 's', 'ticket' => '1', 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.01, 'status' => 'open']);
        DB::table('billing_subscriptions')->where('user_id', $u->id)->update(['grace_until' => now()->subMinute()]);
        $this->assertSame(1, app(BillingService::class)->sweep());
        $this->assertSame('expired', $u->billing()->value('status'));
        $this->assertFalse(app(Entitlements::class)->allows($u, 'live'));
        $this->assertSame('open', DB::table('positions')->where('id', 'pos_open')->value('status'));
    }

    public function test_cancel_keeps_access_until_paid_through_and_refund_flags_review(): void
    {
        $u = $this->customer();
        $this->hook($this->charge($u, 'pay_c'))->assertOk();
        $this->hook(['event' => 'subscription.disable', 'data' => ['id' => 77, 'updated_at' => now()->addMinute()->toIso8601String(),
            'metadata' => ['user_id' => $u->id]]])->assertOk();
        $e = app(Entitlements::class)->for($u);
        $this->assertSame('canceling', $e['state']);
        $this->assertTrue($e['entitled']);

        $this->hook(['event' => 'refund.processed', 'data' => ['id' => 88, 'transaction_reference' => 'pay_c', 'amount' => 1900,
            'metadata' => ['user_id' => $u->id]]])->assertOk();
        $this->assertDatabaseHas('invoices', ['provider_ref' => 'pay_c', 'refund_status' => 'full', 'refunded_cents' => 1900]);
        $this->assertSame('refund', $u->billing()->value('review_reason'));
        $this->assertTrue(app(Entitlements::class)->for($u)['entitled']); // reviewed by a person, never revoked automatically
    }

    public function test_entitlements_gate_live_and_hosted_metatrader(): void
    {
        $u = $this->customer();
        $e = app(Entitlements::class)->for($u);
        $this->assertSame('trial', $e['state']);
        $this->assertFalse($e['limits']['live']);
        $this->assertFalse($e['limits']['hosted_mt']);
        $this->actingAs($u)->postJson('/api/v1/brokers', ['connector' => 'metaapi', 'platform' => 'mt5', 'login' => '1', 'password' => 'x', 'server' => 's'])->assertStatus(402);

        // an expired Pro plan loses paid features and falls back to the free plan's limits
        DB::table('billing_subscriptions')->where('user_id', $u->id)->update(['plan_id' => 'pro', 'status' => 'active', 'current_period_end' => now()->subDay()]);
        $e = app(Entitlements::class)->for($u);
        $this->assertSame('expired', $e['state']);
        $this->assertSame(1, $e['limits']['brokers']);
        $this->assertFalse($e['limits']['live']);
    }

    public function test_superadmin_sets_plans_and_prices_with_an_audit_trail(): void
    {
        $boss = $this->customer(['role' => 'superadmin']);
        $admin = $this->customer(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/plans')->assertForbidden();

        $this->actingAs($boss)->getJson('/api/v1/ops-test-console-path/plans')->assertOk()->assertJsonPath('billing_enabled', true)->assertJsonPath('plans.0.id', 'trial');
        $pro = ['name' => 'Pro', 'description' => 'Live copying', 'price' => 24.5, 'interval' => 'month', 'max_demo_accounts' => 2, 'max_live_accounts' => 3,
            'max_channels' => 8, 'max_orders_month' => 2000, 'features' => ['Risk controls', ' '],
            'allow_live' => true, 'hosted_mt' => true, 'public' => true, 'provider_prices' => ['paddle' => 'pri_123']];
        $this->putJson('/api/v1/ops-test-console-path/plans/pro', $pro)->assertOk()->assertJsonPath('plan.price', 24.5)->assertJsonPath('plan.currency', 'USD');
        $this->getJson('/api/v1/pricing')->assertJsonPath('plans.0.price', 24.5)->assertJsonPath('plans.0.brokers', 5)->assertJsonPath('plans.0.live_accounts', 3)
            ->assertJsonPath('plans.0.channels', 8)->assertJsonPath('plans.0.orders_month', 2000)->assertJsonPath('plans.0.features', ['Risk controls'])
            ->assertJsonPath('plans.0.description', 'Live copying');
        $log = DB::table('audit_log')->where('action', 'plan_updated')->where('entity_id', 'pro')->first();
        $this->assertSame(25, json_decode($log->detail, true)['price']['from']);

        $this->putJson('/api/v1/ops-test-console-path/plans/trial', ['price' => 5] + $pro)->assertStatus(422); // the trial stays free
        $this->postJson('/api/v1/ops-test-console-path/plans', ['id' => 'team', 'price' => 49, 'public' => false] + $pro)->assertOk();
        $this->assertNotContains('team', collect($this->getJson('/api/v1/pricing')->json('plans'))->pluck('id')->all()); // hidden
        $this->postJson('/api/v1/ops-test-console-path/plans', ['id' => 'Bad Id'] + $pro)->assertStatus(422);
    }

    public function test_admin_grants_extends_and_revokes_trials_without_touching_trades(): void
    {
        $boss = $this->customer(['role' => 'superadmin']);
        $u = $this->customer();
        $acct = BrokerAccount::where('user_id', $u->id)->where('connector', 'paper')->value('id');
        DB::table('positions')->insert(['id' => 'pos_t', 'user_id' => $u->id, 'broker_account_id' => $acct, 'channel_id' => 'c',
            'source_message_id' => 1, 'signal_id' => 's', 'ticket' => '7', 'symbol' => 'EURUSD', 'side' => 'sell', 'volume' => 0.01, 'status' => 'open']);
        $this->actingAs($boss);

        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['action' => 'grant', 'days' => 7])->assertStatus(422); // already on one
        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['action' => 'extend', 'days' => 7])->assertOk();
        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['action' => 'revoke'])->assertStatus(422); // a reason is required
        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['action' => 'revoke', 'reason' => 'trial misuse'])->assertOk()->assertJsonPath('state', 'expired');
        $this->assertSame('open', DB::table('positions')->where('id', 'pos_t')->value('status'));
        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['action' => 'grant', 'days' => 10, 'reason' => 'second chance'])->assertOk()->assertJsonPath('state', 'trial');

        foreach (['trial_extended', 'trial_revoked', 'trial_granted'] as $a) {
            $this->assertTrue(DB::table('audit_log')->where('action', $a)->where('subject_user_id', $u->id)->exists(), $a);
        }
        $this->assertSame('trial misuse', DB::table('audit_log')->where('action', 'trial_revoked')->value('reason'));

        $row = collect($this->getJson('/api/v1/ops-test-console-path/users?billing=trialing')->assertOk()->json('users'))->firstWhere('id', $u->id);
        $this->assertSame('trial', $row['access']);
        $this->getJson("/api/v1/ops-test-console-path/users/{$u->id}")->assertOk()->assertJsonPath('access.state', 'trial')
            ->assertJsonMissingPath('brokers.0.credentials_ciphertext');
    }

    public function test_cookie_consent_is_recorded_with_version_and_categories(): void
    {
        $v = config('pipstream.legal_versions.cookies');
        $this->postJson('/api/v1/consent', ['consent_id' => 'c0ffee00-1234-5678-9abc', 'action' => 'reject_optional',
            'categories' => ['analytics' => false, 'marketing' => false], 'version' => $v])->assertNoContent();
        $this->postJson('/api/v1/consent', ['consent_id' => 'c0ffee00-1234-5678-9abc', 'action' => 'custom',
            'categories' => ['analytics' => true, 'marketing' => false], 'version' => $v])->assertNoContent();
        $this->postJson('/api/v1/consent', ['consent_id' => 'c0ffee00-1234-5678-9abc', 'action' => 'accept_all',
            'categories' => ['analytics' => true, 'marketing' => true], 'version' => 'old'])->assertStatus(409);
        $this->postJson('/api/v1/consent', ['consent_id' => 'x', 'action' => 'continued_browsing',
            'categories' => [], 'version' => $v])->assertStatus(422);

        $rows = DB::table('cookie_consents')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertEquals(['necessary' => true, 'analytics' => true, 'marketing' => false], json_decode($rows[1]->categories, true));
        $this->assertSame($v, $rows[1]->version);
        $this->assertNotNull($rows[1]->created_at);
    }

    public function test_signup_records_terms_separately_from_cookies(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'A', 'email' => 'lic@example.com', 'password' => 'long-enough-1', 'accept_terms' => true])->assertOk();
        $uid = DB::table('users')->where('email', 'lic@example.com')->value('id');
        $this->assertDatabaseHas('legal_acceptances', ['user_id' => $uid, 'document' => 'terms', 'version' => config('pipstream.legal_versions.terms')]);
        $this->assertSame(0, DB::table('cookie_consents')->count());

        // an existing customer who accepted older Terms is asked once to accept the current ones
        DB::table('legal_acceptances')->where('user_id', $uid)->where('document', 'terms')->delete();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.legal_outstanding', ['terms']);
        $this->postJson('/api/v1/legal/accept', ['documents' => ['terms'], 'accept' => true])->assertOk()->assertJsonPath('user.legal_outstanding', []);
    }
}
