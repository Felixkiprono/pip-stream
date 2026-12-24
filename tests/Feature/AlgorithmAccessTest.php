<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\CopyRule;
use App\Models\User;
use App\Pipstream\Algorithm;
use App\Pipstream\Ids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The algorithm is locked to the owner's accounts while it is tested; everyone else is a plain copier. */
class AlgorithmAccessTest extends TestCase
{
    use RefreshDatabase;

    private function follow(User $u, int $chat = -100790): Channel
    {
        $ch = Channel::firstOrCreate(['tg_chat_id' => $chat], ['title' => 'Gold', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);

        return $ch;
    }

    private function limits(User $u): array
    {
        return (array) CopyRule::where('user_id', $u->id)->first()->limits;
    }

    private function position(User $u, Channel $ch, string $ticket): string
    {
        DB::table('positions')->insert(['id' => $id = Ids::new('pos'), 'user_id' => $u->id, 'channel_id' => $ch->id, 'signal_id' => 'sig_a',
            'broker_account_id' => $u->brokerAccounts()->first()->id, 'source_message_id' => 1, 'ticket' => $ticket, 'symbol' => 'XAUUSD',
            'side' => 'buy', 'volume' => 0.01, 'open_price' => 4100, 'status' => 'open']);

        return $id;
    }

    public function test_customers_on_any_plan_cannot_turn_it_on(): void
    {
        foreach (['pro', 'lifetime', 'trial'] as $i => $plan) {
            $u = $this->customer();
            DB::table('billing_subscriptions')->where('user_id', $u->id)->update(['plan_id' => $plan]);
            $url = '/api/v1/channels/'.$this->follow($u, -100790 - $i)->id.'/rule';
            $this->actingAs($u)->putJson($url, ['style' => 'fixed', 'fixed_lots' => 0.02, 'strategy' => 'bank_half'])->assertForbidden();
            $this->putJson($url, ['style' => 'fixed', 'fixed_lots' => 0.02, 'strategy' => null])->assertOk();
            $this->assertArrayNotHasKey('strategy', $this->limits($u));
            $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonMissingPath('user.algorithm');
        }
    }

    public function test_owner_accounts_can(): void
    {
        $boss = $this->customer(['role' => 'superadmin']);
        $mine = $this->customer();
        $mine->forceFill(['algo_access' => true])->save();
        foreach ([$boss, $mine] as $i => $u) {
            $ch = $this->follow($u, -100795 - $i);
            $this->actingAs($u)->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'fixed', 'strategy' => 'bank_half', 'enter_on_now' => true, 'trail_pips' => 40])->assertOk();
            $this->assertSame('bank_half', $this->limits($u)['strategy']);
            $this->assertArrayNotHasKey('trail_pips', $this->limits($u));
        }
        $this->actingAs($mine)->getJson('/api/v1/auth/me')->assertJsonPath('user.algorithm', true);
    }

    public function test_only_the_superadmin_switches_it_and_off_means_plain_copying(): void
    {
        $u = $this->customer();
        $ch = $this->follow($u);
        $url = "/api/v1/ops-test-console-path/users/{$u->id}/algorithm";
        $this->actingAs($this->customer(['role' => 'admin']))->postJson($url, ['on' => true])->assertForbidden();
        $this->actingAs($u)->postJson($url, ['on' => true])->assertNotFound();
        $this->assertFalse(Algorithm::allowed($u->fresh()));

        $boss = $this->customer(['role' => 'superadmin']);
        $this->actingAs($boss)->postJson($url, ['on' => true])->assertOk();
        $this->actingAs($u->fresh())->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'fixed', 'strategy' => 'bank_half', 'hold_hours' => 2])->assertOk();
        $a = $this->position($u, $ch, '1');

        $this->actingAs($boss)->postJson($url, ['on' => false])->assertOk();
        $l = $this->limits($u);
        $this->assertArrayNotHasKey('strategy', $l);
        $this->assertEqualsWithDelta(now()->timestamp, $l['strategy_ended'], 5);
        $this->assertSame('open', DB::table('positions')->where('id', $a)->value('status'));
        $this->assertSame(2, DB::table('audit_log')->whereIn('action', ['user_algorithm_on', 'user_algorithm_off'])->count());

        // saving the channel's settings keeps the time limit of the trades it opened
        $this->actingAs($u->fresh())->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'balanced', 'strategy' => null])->assertOk();
        $this->assertSame($l['strategy_ended'], $this->limits($u)['strategy_ended']);
    }

    public function test_take_half_asks_the_engine_only_for_its_own_trades(): void
    {
        $u = $this->customer();
        $u->forceFill(['algo_access' => true])->save();
        $ch = $this->follow($u);
        $a = $this->position($u, $ch, '1');
        $this->actingAs($u)->postJson("/api/v1/trades/{$a}/take-half")->assertStatus(422);   // one part left
        $this->position($u, $ch, '2');
        $this->postJson("/api/v1/trades/{$a}/take-half")->assertStatus(422);                  // strategy is off
        $this->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'fixed', 'strategy' => 'bank_half'])->assertOk();
        $this->postJson("/api/v1/trades/{$a}/take-half")->assertOk();
        $sent = collect($this->streamEvents('user.command'))->pluck('payload')->firstWhere('action', 'take_half');
        $this->assertSame($a, $sent['position_id']);
        $this->getJson('/api/v1/trades?status=open')->assertJsonPath('trades.0.halving', true);

        $other = $this->customer();
        $this->actingAs($other)->postJson("/api/v1/trades/{$a}/take-half")->assertForbidden();
        $other->forceFill(['algo_access' => true])->save();
        $this->actingAs($other->fresh())->postJson("/api/v1/trades/{$a}/take-half")->assertNotFound();
    }

    public function test_the_migration_gives_it_to_the_owner_and_turns_it_off_for_everyone_else(): void
    {
        config(['pipstream.algorithm_emails' => ['owner@example.com']]);
        $mine = $this->customer(['email' => 'Owner@example.com']);
        $boss = $this->customer(['role' => 'superadmin']);
        $other = $this->customer();
        foreach ([$mine, $boss, $other] as $i => $u) {
            CopyRule::create(['user_id' => $u->id, 'channel_id' => $this->follow($u, -100800 - $i)->id, 'mode' => 'paper', 'enabled' => true,
                'sizing_mode' => 'fixed', 'fixed_lots' => 0.02, 'max_lot' => 1, 'limits' => ['strategy' => 'bank_half', 'strategy_since' => 5],
                'broker_account_id' => $u->brokerAccounts()->first()->id]);
        }
        $m = require database_path('migrations/2026_12_24_000010_users_algo_access.php');
        $m->down();
        $m->up();
        $this->assertTrue(Algorithm::allowed($mine->fresh()));
        $this->assertTrue(Algorithm::allowed($boss->fresh()));
        $this->assertFalse(Algorithm::allowed($other->fresh()));
        $this->assertSame('bank_half', $this->limits($mine)['strategy']);
        $this->assertSame('bank_half', $this->limits($boss)['strategy']);
        $this->assertArrayNotHasKey('strategy', $this->limits($other));
        $this->assertArrayHasKey('strategy_ended', $this->limits($other));
    }
}
