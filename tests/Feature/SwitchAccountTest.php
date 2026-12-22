<?php

namespace Tests\Feature;

use App\Models\BrokerAccount;
use App\Models\Channel;
use App\Models\CopyRule;
use App\Models\User;
use App\Pipstream\Accounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Practice / Live switch: every channel moves to one account, and nothing else changes. */
class SwitchAccountTest extends TestCase
{
    use RefreshDatabase;

    private const LIMITS = ['max_open_trades' => 3, 'trail_pips' => 50, 'require_sl' => false];

    private function follow(User $u, array $rule = []): CopyRule
    {
        $ch = Channel::create(['tg_chat_id' => -random_int(10 ** 9, 10 ** 12), 'title' => 'Gold', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);

        return CopyRule::create($rule + ['user_id' => $u->id, 'channel_id' => $ch->id, 'broker_account_id' => $this->paper($u)->id,
            'mode' => 'paper', 'enabled' => true, 'sizing_mode' => 'fixed', 'fixed_lots' => 0.05, 'max_lot' => 1,
            'tp_split' => 'equal', 'filters' => [], 'limits' => self::LIMITS]);
    }

    private function paper(User $u): BrokerAccount
    {
        return app(Accounts::class)->practiceAccount($u);
    }

    /** A MetaTrader whose terminal has just checked in with this account. */
    private function metatrader(User $u, bool $demo, ?array $state = []): string
    {
        $res = $this->actingAs($u)->postJson('/api/v1/brokers', ['connector' => 'ea_bridge', 'platform' => 'mt5'])->assertOk();
        if ($state !== null) {
            $this->call('POST', '/ea/v1/sync', [], [], [], ['HTTP_X-PipStream-Key' => $res->json('ea_key'), 'CONTENT_TYPE' => 'application/json'],
                json_encode(['state' => $state + ['balance' => 250, 'equity' => 262.5, 'currency' => 'USD', 'login' => '81234567', 'server' => 'S',
                    'company' => 'Exness', 'demo' => $demo, 'trade_allowed' => true,
                    'positions' => [['ticket' => '1', 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.01, 'open_price' => 2000, 'profit' => 12.5]]]]))->assertOk();
        }

        return $res->json('broker.id');
    }

    private function pro(User $u): void
    {
        DB::table('billing_subscriptions')->where('user_id', $u->id)->update(['plan_id' => 'pro', 'status' => 'active']);
    }

    private function switchTo(string $id, array $extra = [])
    {
        return $this->postJson('/api/v1/channels/account', ['broker_account_id' => $id] + $extra);
    }

    public function test_demo_and_back_to_practice_keeps_every_other_setting(): void
    {
        $u = $this->customer();
        $on = $this->follow($u);
        $off = $this->follow($u, ['enabled' => false]);
        $mt = $this->metatrader($u, true);

        $this->switchTo($mt)->assertOk()->assertJsonPath('moved', 2)->assertJsonPath('trading.mode', 'live')
            ->assertJsonPath('trading.accounts.0.id', $mt)->assertJsonPath('trading.accounts.0.kind', 'demo')
            ->assertJsonPath('trading.accounts.0.channels', 1)->assertJsonPath('trading.accounts.0.open_profit', 12.5);
        foreach ([$on, $off] as $rule) {
            $now = $rule->fresh();
            $this->assertSame([$mt, 'live', 0.05, $rule->enabled], [$now->broker_account_id, $now->mode, $now->fixed_lots, $now->enabled]);
            $this->assertEquals(self::LIMITS, $now->limits);
        }

        $this->switchTo($this->paper($u)->id)->assertOk()->assertJsonPath('moved', 2)->assertJsonPath('trading.mode', 'practice');
        $this->assertSame(['paper', 0.05], [$on->fresh()->mode, $on->fresh()->fixed_lots]);
        $this->switchTo($this->paper($u)->id)->assertOk()->assertJsonPath('moved', 0);
    }

    public function test_real_money_asks_first_and_moves_nothing_until_yes(): void
    {
        $u = $this->customer();
        $this->pro($u);
        $rule = $this->follow($u);
        $mt = $this->metatrader($u, false);
        $this->switchTo($mt)->assertStatus(409)->assertJsonPath('needs_live_confirm', true)->assertJsonPath('account.login', '81234567');
        $this->assertSame('paper', $rule->fresh()->mode);
        $this->switchTo($mt, ['confirm_live' => true])->assertOk()->assertJsonPath('trading.accounts.0.kind', 'real');
        $this->assertSame('live', $rule->fresh()->mode);
        $this->assertDatabaseHas('audit_log', ['action' => 'live_confirm', 'entity_id' => $mt]);
    }

    public function test_real_money_needs_a_plan_with_live_and_a_terminal_we_can_see(): void
    {
        $u = $this->customer();   // the trial has no live trading
        $rule = $this->follow($u);
        $this->switchTo($this->metatrader($u, false), ['confirm_live' => true])->assertStatus(402);

        $v = $this->customer();
        $this->pro($v);
        $other = $this->follow($v);
        $this->switchTo($this->metatrader($v, false, null), ['confirm_live' => true])->assertStatus(422);
        $this->assertSame(['paper', 'paper'], [$rule->fresh()->mode, $other->fresh()->mode]);
    }

    public function test_only_your_own_connected_accounts(): void
    {
        $other = $this->customer();
        $theirs = $this->metatrader($other, true);
        $u = $this->customer();
        $rule = $this->follow($u);
        $this->actingAs($u);
        $this->switchTo($theirs)->assertNotFound();
        $mine = $this->metatrader($u, true);
        BrokerAccount::whereKey($mine)->update(['enabled' => false]);
        $this->switchTo($mine)->assertNotFound();
        $this->assertSame('paper', $rule->fresh()->mode);
    }

    public function test_watch_only_channels_stay_watch_only_and_strategy_timer_restarts(): void
    {
        $u = $this->customer();
        $mt = $this->metatrader($u, true);
        $watch = $this->follow($u, ['mode' => 'shadow', 'broker_account_id' => $mt]);
        $half = $this->follow($u, ['limits' => ['strategy' => 'bank_half', 'strategy_since' => 5]]);
        $this->switchTo($mt)->assertOk()->assertJsonPath('moved', 1)->assertJsonPath('trading.watch_only', 1);
        $this->assertSame('shadow', $watch->fresh()->mode);
        $this->assertGreaterThan(1000, $half->fresh()->limits['strategy_since']);
    }

    public function test_results_can_show_practice_and_metatrader_apart(): void
    {
        $u = $this->customer();
        $rule = $this->follow($u);
        $mt = $this->metatrader($u, true);
        $sig = 'sig_'.uniqid();
        DB::table('signals')->insert(['id' => $sig, 'channel_id' => $rule->channel_id, 'message_id' => 1, 'status' => 'parsed', 'kind' => 'open',
            'payload' => '{}', 'trace_id' => 'tr_1', 'created_at' => now()]);
        foreach ([[$this->paper($u)->id, 100], [$mt, -7]] as $i => [$acc, $profit]) {
            DB::table('positions')->insert(['id' => 'pos_'.uniqid().$i, 'user_id' => $u->id, 'broker_account_id' => $acc, 'channel_id' => $rule->channel_id,
                'source_message_id' => 1, 'signal_id' => $sig, 'ticket' => "t{$i}", 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.01, 'open_price' => 1, 'status' => 'closed',
                'profit' => $profit, 'opened_at' => now(), 'closed_at' => now()]);
        }
        $this->getJson('/api/v1/stats?money=practice')->assertOk()->assertJsonPath('totals.pnl', 100)->assertJsonPath('channels.0.pnl', 100);
        $this->getJson('/api/v1/stats?money=live')->assertOk()->assertJsonPath('totals.pnl', -7)->assertJsonPath('symbols.0.pnl', -7);
        $this->getJson('/api/v1/stats')->assertOk()->assertJsonPath('totals.pnl', 93);
        $this->getJson('/api/v1/trading')->assertOk()->assertJsonPath('accounts.0.closed_today', -7);
        $this->assertTrue($this->getJson('/api/v1/home')->json('onboarding.real_broker'));
    }
}
