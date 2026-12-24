<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\ParserProfile;
use App\Pipstream\EventHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Signals in pieces ("XAUUSD BUY NOW", then the SL/TP post): the customer's setting, the
 *  admin's channel wording, and what the customer is told. */
class SplitSignalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_enter_on_now_is_off_by_default_and_survives_a_style_change(): void
    {
        $u = $this->customer();
        $ch = Channel::create(['tg_chat_id' => -100779, 'title' => 'Gold Hunter ICT', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);
        $this->actingAs($u)->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'balanced'])->assertOk();
        $this->assertArrayNotHasKey('enter_on_now', (array) json_decode(DB::table('copy_rules')->value('limits'), true));

        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'balanced', 'enter_on_now' => true,
            'safety_sl_pips' => 120, 'be_plus_pips' => 0])->assertOk();
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'careful'])->assertOk();
        $limits = json_decode(DB::table('copy_rules')->value('limits'), true);
        $this->assertTrue($limits['enter_on_now']);
        $this->assertEquals(120, $limits['safety_sl_pips']);
        $this->assertEquals(0, $limits['be_plus_pips']);

        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'careful', 'enter_on_now' => false])->assertOk();
        $this->assertArrayNotHasKey('enter_on_now', json_decode(DB::table('copy_rules')->value('limits'), true));
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'careful', 'safety_sl_pips' => 2])->assertStatus(422);
    }

    public function test_bank_half_strategy_saves_survives_a_style_change_and_turns_off(): void
    {
        $u = $this->customer();
        $u->forceFill(['algo_access' => true])->save();
        $ch = Channel::create(['tg_chat_id' => -100780, 'title' => 'Gold', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);
        $url = "/api/v1/channels/{$ch->id}/rule";
        $limits = fn () => (array) json_decode(DB::table('copy_rules')->value('limits'), true);

        // 0.01 can't be halved
        $this->actingAs($u)->putJson($url, ['style' => 'fixed', 'fixed_lots' => 0.01, 'strategy' => 'bank_half'])->assertStatus(422);
        $this->putJson($url, ['style' => 'fixed', 'strategy' => 'made_up'])->assertStatus(422);

        // it always trades a fixed size: 0.02 unless the customer picks another
        $this->putJson($url, ['style' => 'balanced', 'strategy' => 'bank_half', 'hold_hours' => 0])->assertOk();
        $rule = DB::table('copy_rules')->first();
        $this->assertSame('fixed', $rule->sizing_mode);
        $this->assertEquals(0.02, (float) $rule->fixed_lots);
        $this->assertSame('bank_half', $limits()['strategy']);
        $this->assertEquals(0, $limits()['hold_hours']);
        $this->assertArrayNotHasKey('use_tps', $limits());
        $since = $limits()['strategy_since'];
        $this->assertEqualsWithDelta(now()->timestamp, $since, 5);

        $this->travel(1)->hours();
        $this->putJson($url, ['style' => 'fixed', 'fixed_lots' => 0.04, 'use_tps' => true, 'hold_hours' => 4])->assertOk();
        $this->putJson($url, ['style' => 'bold'])->assertOk();
        $this->assertEquals(0.04, (float) DB::table('copy_rules')->value('fixed_lots'));
        $this->assertTrue($limits()['use_tps']);
        $this->assertEquals(4, $limits()['hold_hours']);
        $this->assertSame($since, $limits()['strategy_since']);

        $this->putJson($url, ['style' => 'balanced', 'strategy' => null])->assertOk();
        $this->assertArrayNotHasKey('strategy', $limits());
        $this->assertSame('risk_pct', DB::table('copy_rules')->value('sizing_mode'));
    }

    public function test_waiting_orders_are_not_announced_as_trades(): void
    {
        $u = $this->customer();
        $ev = ['user_id' => $u->id, 'status' => 'executed', 'symbol' => 'XAUUSD', 'side' => 'sell', 'volume' => 0.01, 'ticket' => '7',
            'sl' => 4133, 'tp' => null, 'profit' => null, 'mode' => 'paper', 'signal_id' => 'sig_x', 'order_type' => 'limit'];
        (new EventHandler)(['topic' => 'trade.executed', 'payload' => ['action' => 'open', 'price' => 4126] + $ev]);
        (new EventHandler)(['topic' => 'trade.executed', 'payload' => ['action' => 'close', 'price' => null] + $ev]);
        (new EventHandler)(['topic' => 'risk.limit_hit', 'payload' => ['user_id' => $u->id, 'limit' => 'already_banked', 'signal_id' => 'sig_x']]);
        $titles = $u->notifications()->get()->pluck('data.title')->sort()->values()->all();
        $this->assertSame(['Order cancelled: sell 0.01 XAUUSD (practice)', 'Order placed: sell 0.01 XAUUSD (practice)'], $titles);
    }

    public function test_protection_settings_save_and_survive_a_style_change(): void
    {
        $u = $this->customer();
        $ch = Channel::create(['tg_chat_id' => -100781, 'title' => 'Gold Hunter ICT', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);
        $this->actingAs($u)->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'balanced', 'require_sl' => false,
            'max_open_trades' => 2, 'max_lot' => 0.3, 'max_daily_loss' => 50])->assertOk();
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'bold'])->assertOk();
        $rule = DB::table('copy_rules')->first();
        $limits = json_decode($rule->limits, true);
        $this->assertFalse($limits['require_sl']);
        $this->assertSame(2, $limits['max_open_trades']);
        $this->assertEquals(50, $limits['max_daily_loss']);
        $this->assertEquals(0.3, (float) $rule->max_lot);

        // cleared: back to the style's defaults, stop loss required again
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'bold', 'require_sl' => true,
            'max_open_trades' => null, 'max_lot' => null, 'max_daily_loss' => null])->assertOk();
        $rule = DB::table('copy_rules')->first();
        $limits = json_decode($rule->limits, true);
        $this->assertArrayNotHasKey('require_sl', $limits);
        $this->assertSame(8, $limits['max_open_trades']);
        $this->assertArrayNotHasKey('max_daily_loss', $limits);
        $this->assertEquals(2.0, (float) $rule->max_lot);
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'bold', 'max_open_trades' => 0])->assertStatus(422);
    }

    public function test_trade_management_settings_save_and_survive_a_style_change(): void
    {
        $u = $this->customer();
        $ch = Channel::create(['tg_chat_id' => -100780, 'title' => 'Gold Hunter ICT', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);
        $this->actingAs($u)->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'balanced', 'be_after_tp1' => true,
            'trail_pips' => 50, 'close_on_delete' => true, 'max_entry_pips' => 30])->assertOk();
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'careful'])->assertOk();
        $limits = json_decode(DB::table('copy_rules')->value('limits'), true);
        $this->assertTrue($limits['be_after_tp1']);
        $this->assertEquals(50, $limits['trail_pips']);
        $this->assertSame('close', $limits['on_delete']);
        $this->assertEquals(30, $limits['max_entry_pips']);

        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'careful', 'be_after_tp1' => false,
            'trail_pips' => null, 'close_on_delete' => false, 'max_entry_pips' => 0])->assertOk();
        $limits = json_decode(DB::table('copy_rules')->value('limits'), true);
        foreach (['be_after_tp1', 'trail_pips', 'on_delete', 'max_entry_pips'] as $k) {
            $this->assertArrayNotHasKey($k, $limits);
        }
    }

    public function test_admin_sets_a_channels_wording(): void
    {
        $p = ParserProfile::firstOrCreate(['id' => 'pp_default'], ['name' => 'Default', 'config' => []]);
        $v = $p->version;
        $this->actingAs($this->customer())->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", ['close_words' => ['x']])
            ->assertNotFound();
        $admin = $this->customer(['role' => 'admin']);
        $this->actingAs($admin)->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", [
            'followups_without_reply' => true, 'partial_words' => [' pay yourself ', '', 'pay yourself'],
            'pip_sizes' => ['XAUUSD' => 1],
        ])->assertOk()->assertJsonPath('profile.config.partial_words', ['pay yourself']);
        $p->refresh();
        $this->assertTrue($p->config['followups_without_reply']);
        $this->assertEquals(['XAUUSD' => 1], $p->config['pip_sizes']);
        $this->assertSame($v + 1, $p->version);
        $this->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", ['pip_sizes' => ['gold!' => 1]])->assertStatus(422);
        // an empty pip-size box is stored as {} (the engine reads a map), also after later saves
        $this->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", ['pip_sizes' => []])->assertOk();
        $this->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", ['followups_without_reply' => false])->assertOk();
        $raw = \Illuminate\Support\Facades\DB::table('parser_profiles')->where('id', $p->id)->value('config');
        $this->assertStringContainsString('"pip_sizes":{}', str_replace(' ', '', $raw));
    }

    public function test_customer_is_told_when_the_levels_never_came_and_not_while_waiting(): void
    {
        $u = $this->customer();
        $limit = fn (string $l, string $d = '') => (new EventHandler)(['topic' => 'risk.limit_hit', 'trace_id' => 't',
            'payload' => ['user_id' => $u->id, 'broker_account_id' => 'b', 'copy_rule_id' => 'r', 'signal_id' => 's',
                'limit' => $l, 'detail' => $d]]);
        $limit('levels_to_follow');
        $this->assertSame(0, $u->notifications()->count());   // the SL/TP post will open it: nothing to say
        $limit('levels_missing', 'BUY XAUUSD: no SL/TP from the channel; 3 trade(s) on the safety stop loss at 3481.8');
        $n = $u->notifications()->first()->data;
        $this->assertSame('levels_missing', $n['kind']);
        $this->assertStringContainsString('3481.8', $n['body']);
    }
}
