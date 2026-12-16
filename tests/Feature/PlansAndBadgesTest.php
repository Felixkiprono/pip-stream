<?php

namespace Tests\Feature;

use App\Models\BrokerAccount;
use App\Pipstream\Bus;
use App\Pipstream\LiveGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Pro ($25) and Max ($36) seeded, the free trial off the price list, plan limits and status badges. */
class PlansAndBadgesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pipstream.geo_provider' => '', 'pipstream.fx_url' => '', 'billing.enabled' => false]);
        Cache::flush();
    }

    public function test_pro_and_max_are_seeded_and_the_trial_is_not_on_sale(): void
    {
        $plans = $this->getJson('/api/v1/pricing')->assertOk()->assertJsonPath('early_access', true)->json('plans');
        $this->assertSame(['pro', 'max'], array_column($plans, 'id'));
        $this->assertSame([25, 36], array_column($plans, 'price'));
        $this->assertSame([8, 20], array_column($plans, 'channels'));
        $this->assertSame([2, 3], array_column($plans, 'demo_accounts'));
        $this->assertSame([2, 5], array_column($plans, 'live_accounts'));
        $this->assertSame([2000, 5000], array_column($plans, 'orders_month'));

        // a new sign-up still practises (trial plan behind the scenes), and can ask for early access to Max
        $u = $this->customer();
        $this->assertSame('trialing', $u->billing->status);
        $this->actingAs($u)->postJson('/api/v1/early-access', ['plan' => 'max'])->assertOk();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.plan.badges.0.key', 'early_access')->assertJsonPath('user.plan.badges.0.detail', 'Max');
    }

    public function test_badges_for_each_status(): void
    {
        $founding = $this->customer();
        $founding->forceFill(['founding_number' => 1])->save();
        app(\App\Pipstream\Accounts::class)->grantLifetime($founding);
        $max = $this->customer();
        DB::table('billing_subscriptions')->where('user_id', $max->id)->update(['plan_id' => 'max', 'status' => 'active', 'current_period_end' => now()->addDays(10)]);
        $waiting = $this->customer();
        DB::table('hosting_requests')->insert(['id' => 'hr_1', 'user_id' => $waiting->id, 'status' => 'waitlist', 'terms_version' => 'x',
            'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $boss = $this->customer(['role' => 'superadmin']);
        $rows = collect($this->actingAs($boss)->getJson('/api/v1/ops-test-console-path/users')->assertOk()->json('users'))->keyBy('id');
        $this->assertSame(['founding'], array_column($rows[$founding->id]['badges'], 'key'));
        $this->assertSame(['max'], array_column($rows[$max->id]['badges'], 'key'));
        $this->assertSame(['hosting'], array_column($rows[$waiting->id]['badges'], 'key'));
        $this->getJson("/api/v1/ops-test-console-path/users/{$max->id}")->assertJsonPath('badges.0.label', 'Max');
        $this->assertStringContainsString('💎 Max', \App\Pipstream\Badges::line($max));
    }

    public function test_live_account_limit_comes_from_the_plan(): void
    {
        $u = $this->customer();
        $real = function () use ($u) {
            $b = BrokerAccount::create(['user_id' => $u->id, 'connector' => 'ea_bridge', 'label' => 'MT5', 'symbol_map' => [], 'enabled' => true]);
            $state = ['demo' => false, 'login' => (string) random_int(1000, 99999)];
            app(Bus::class)->redis()->client()->set(config('pipstream.stream_prefix').":eares:{$b->id}:state", json_encode($state));

            return $b;
        };
        // practice / trial: no real-money accounts
        $this->actingAs($u)->postJson('/api/v1/brokers/'.$real()->id.'/live-confirm')->assertStatus(402);

        DB::table('billing_subscriptions')->where('user_id', $u->id)->update(['plan_id' => 'pro', 'status' => 'active', 'current_period_end' => now()->addMonth()]);
        $a = $real();
        $this->postJson("/api/v1/brokers/{$a->id}/live-confirm")->assertOk();
        $this->postJson("/api/v1/brokers/{$a->id}/live-confirm")->assertOk();   // the same account again is fine
        $this->postJson('/api/v1/brokers/'.$real()->id.'/live-confirm')->assertOk();
        $this->postJson('/api/v1/brokers/'.$real()->id.'/live-confirm')->assertStatus(402)->assertJsonPath('message', fn ($m) => str_contains($m, '2 live'));
        $this->assertSame(2, \App\Pipstream\Accounts::liveAccounts($u));
    }
}
