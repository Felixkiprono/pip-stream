<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PricingEarlyAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pipstream.paystack_secret' => null, 'pipstream.geo_provider' => '', 'pipstream.fx_url' => 'https://open.er-api.com/v6/latest/USD']);
        Cache::flush();
    }

    private function fx(float $kes = 129.0): void
    {
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'base_code' => 'USD', 'time_last_update_unix' => 1765670400,
            'rates' => ['USD' => 1, 'KES' => $kes, 'EUR' => 0.92, 'XYZ' => 5]])]);
    }

    public function test_prices_are_usd_with_an_estimate_only_when_asked(): void
    {
        $this->fx();
        $this->getJson('/api/v1/pricing', ['CF-IPCountry' => 'KE'])->assertOk()
            ->assertJsonPath('display_currency', 'USD')->assertJsonPath('country', 'KE')->assertJsonPath('suggested_currency', 'KES')
            ->assertJsonPath('plans.0.id', 'pro')->assertJsonPath('plans.0.price', 25)->assertJsonPath('plans.0.currency', 'USD')
            ->assertJsonPath('plans.0.local', null)->assertJsonPath('early_access', true);

        $this->getJson('/api/v1/pricing?currency=KES')->assertJsonPath('display_currency', 'KES')
            ->assertJsonPath('plans.0.price', 25)->assertJsonPath('plans.0.local.currency', 'KES')->assertJsonPath('plans.0.local.amount', 3230)
            ->assertJsonPath('plans.1.id', 'max')->assertJsonPath('plans.1.price', 36); // the free trial is not on sale
        // unknown or unsupported currency: USD only
        $this->getJson('/api/v1/pricing?currency=XYZ')->assertJsonPath('display_currency', 'USD')->assertJsonPath('plans.0.local', null);
        Http::assertSentCount(1); // rates are cached
    }

    public function test_falls_back_to_usd_when_the_rates_api_fails(): void
    {
        Http::fake(['open.er-api.com/*' => Http::response('down', 500)]);
        $this->getJson('/api/v1/pricing?currency=KES', ['CF-IPCountry' => 'KE'])->assertOk()
            ->assertJsonPath('display_currency', 'USD')->assertJsonPath('plans.0.local', null)
            ->assertJsonPath('suggested_currency', null)->assertJsonPath('currencies.0.code', 'USD');

    }

    public function test_an_outage_after_a_good_fetch_keeps_the_last_good_rates(): void
    {
        Http::fakeSequence('open.er-api.com/*')
            ->push(['result' => 'success', 'base_code' => 'USD', 'rates' => ['USD' => 1, 'KES' => 130]])
            ->push('down', 500);
        $this->getJson('/api/v1/pricing?currency=KES')->assertJsonPath('plans.0.local.amount', 3250);
        Cache::forget('fx:usd'); // the fresh copy expires
        $this->getJson('/api/v1/pricing?currency=KES')->assertJsonPath('plans.0.local.amount', 3250);
        Http::assertSentCount(2);
    }

    public function test_customer_picks_a_currency_and_billing_shows_the_estimate(): void
    {
        $this->fx();
        $u = $this->customer();
        $this->actingAs($u)->getJson('/api/v1/billing')->assertJsonPath('display_currency', 'USD')->assertJsonPath('early_access', true);
        $this->putJson('/api/v1/settings', ['price_currency' => 'NOPE'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['price_currency' => 'KES'])->assertOk()->assertJsonPath('price_currency', 'KES');
        $this->getJson('/api/v1/billing')->assertJsonPath('display_currency', 'KES')->assertJsonPath('plans.0.local.amount', 3230)
            ->assertJsonPath('plans.0.price', 25);
        $this->putJson('/api/v1/settings', ['price_currency' => 'USD'])->assertJsonPath('price_currency', null);
    }

    public function test_early_access_from_the_landing_page_and_the_app(): void
    {
        $this->fx();
        $this->postJson('/api/v1/early-access', ['plan' => 'pro'])->assertStatus(422); // email needed signed out
        $this->postJson('/api/v1/early-access', ['plan' => 'trial', 'email' => 'a@example.com'])->assertStatus(422);
        $this->postJson('/api/v1/early-access', ['plan' => 'pro', 'email' => 'A@Example.com', 'currency' => 'KES'], ['CF-IPCountry' => 'KE'])->assertOk();
        $this->postJson('/api/v1/early-access', ['plan' => 'pro', 'email' => 'a@example.com'])->assertOk(); // same answer, no second row
        $this->assertSame(1, DB::table('access_requests')->count());
        $row = DB::table('access_requests')->first();
        $this->assertSame(['a@example.com', 'KE', 'KES', 2500, 'pending'], [$row->email, $row->country, $row->currency, $row->price_cents, $row->status]);

        $u = $this->customer();
        $this->actingAs($u)->getJson('/api/v1/billing')->assertJsonPath('request', null);
        $this->postJson('/api/v1/early-access', ['plan' => 'pro', 'note' => 'Exness MT5'])->assertOk()->assertJsonPath('request.status', 'pending');
        $this->getJson('/api/v1/billing')->assertJsonPath('request.plan_id', 'pro');
        $this->postJson('/api/v1/early-access/withdraw')->assertOk()->assertJsonPath('request.status', 'withdrawn');

        // founding / lifetime members already have Pro free: nothing to request
        $f = $this->customer();
        app(\App\Pipstream\Accounts::class)->grantLifetime($f);
        $this->actingAs($f)->postJson('/api/v1/early-access', ['plan' => 'pro'])->assertStatus(422);

        // only the superadmin sees and sorts the list
        $this->actingAs($u)->getJson('/api/v1/ops-test-console-path/early-access')->assertNotFound();
        $this->actingAs($this->customer(['role' => 'admin']))->getJson('/api/v1/ops-test-console-path/early-access')->assertForbidden();
        $boss = $this->customer(['role' => 'superadmin']);
        $this->actingAs($boss)->getJson('/api/v1/ops-test-console-path/early-access')->assertOk()->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.email', 'a@example.com');
        $this->putJson("/api/v1/ops-test-console-path/early-access/{$row->id}", ['status' => 'invited', 'admin_note' => 'batch 1'])->assertOk();
        $this->assertTrue(DB::table('audit_log')->where('action', 'access_status_changed')->exists());
        $this->getJson('/api/v1/ops-test-console-path/early-access?status=all')->assertJsonCount(2, 'requests');
    }
}
