<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\User;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Customer automation history: scoping, lifecycle stages, settings snapshots, read-only replay, exports. */
class AutomationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private int $msg = 100;

    private function channel(string $title = 'Gold Room'): string
    {
        $id = Ids::new('ch');
        DB::table('channels')->insert(['id' => $id, 'tg_chat_id' => random_int(1, PHP_INT_MAX), 'title' => $title, 'parser_profile_id' => 'pp_default']);

        return $id;
    }

    private function follow(User $u, string $ch, ?string $since = null): CopyRule
    {
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch, 'created_at' => $since ?? now()->subDay()]);

        return CopyRule::create(['user_id' => $u->id, 'channel_id' => $ch, 'broker_account_id' => app(Accounts::class)->practiceAccount($u)->id,
            'mode' => 'paper', 'enabled' => true, 'sizing_mode' => 'fixed', 'fixed_lots' => 0.01, 'max_lot' => 1, 'tp_split' => 'equal', 'filters' => [], 'limits' => []]);
    }

    private function signal(string $ch, string $status = 'parsed', ?string $at = null): string
    {
        $id = Ids::new('sig');
        DB::table('signals')->insert(['id' => $id, 'channel_id' => $ch, 'message_id' => $this->msg++, 'status' => $status, 'kind' => $status === 'parsed' ? 'open' : null,
            'symbol' => $status === 'parsed' ? 'XAUUSD' : null, 'side' => $status === 'parsed' ? 'buy' : null, 'reason' => $status === 'parsed' ? null : 'not a signal',
            'payload' => json_encode(['raw_text' => 'GOLD BUY 2400 SL 2390 TP 2410', 'sl' => 2390, 'tps' => [2410], 'entry' => 2400]),
            'trace_id' => 'tr_'.Str::random(8), 'created_at' => $at ?? now()->subMinutes(10)]);

        return $id;
    }

    private function trade(User $u, CopyRule $rule, string $sig, ?string $status = 'executed', string $ticket = '5001'): string
    {
        $iid = Ids::new('int');
        DB::table('trade_intents')->insert(['id' => $iid, 'idempotency_key' => Str::random(20), 'copy_rule_id' => $rule->id, 'user_id' => $u->id,
            'broker_account_id' => $rule->broker_account_id, 'signal_id' => $sig, 'action' => 'open',
            'payload' => json_encode(['action' => 'open', 'side' => 'buy', 'volume' => 0.01, 'symbol' => 'XAUUSD', 'sl' => 2390, 'tp' => 2410, 'tp_index' => 1, 'broker_account_id' => $rule->broker_account_id]),
            'expires_at' => now()->subMinutes(9), 'created_at' => now()->subMinutes(9)]);
        if ($status) {
            DB::table('orders')->insert(['id' => Ids::new('ord'), 'intent_id' => $iid, 'user_id' => $u->id, 'broker_account_id' => $rule->broker_account_id,
                'action' => 'open', 'status' => $status, 'ticket' => $status === 'executed' ? $ticket : null, 'symbol' => 'XAUUSD', 'side' => 'buy',
                'volume' => 0.01, 'price' => 2400.5, 'error' => $status === 'executed' ? null : 'market closed', 'latency_ms' => 420, 'created_at' => now()->subMinutes(9)]);
        }
        if ($status === 'executed') {
            DB::table('positions')->insert(['id' => Ids::new('pos'), 'user_id' => $u->id, 'broker_account_id' => $rule->broker_account_id, 'channel_id' => $rule->channel_id,
                'source_message_id' => 1, 'signal_id' => $sig, 'tp_index' => 1, 'ticket' => $ticket, 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.01,
                'open_price' => 2400.5, 'sl' => 2390, 'tp' => 2410, 'opened_at' => now()->subMinutes(9)]);
        }

        return $iid;
    }

    public function test_history_lists_only_my_signals_with_verified_outcomes(): void
    {
        $me = $this->customer();
        $other = $this->customer();
        $ch = $this->channel();
        $private = $this->channel('Their channel');
        $rule = $this->follow($me, $ch);
        $theirs = $this->follow($other, $private);

        $filled = $this->signal($ch);
        $this->trade($me, $rule, $filled);
        $refused = $this->signal($ch);
        $this->trade($me, $rule, $refused, 'failed');
        $silent = $this->signal($ch);
        $this->trade($me, $rule, $silent, null);
        $nothing = $this->signal($ch);
        $chat = $this->signal($ch, 'rejected');
        $before = $this->signal($ch, 'parsed', now()->subDays(3)->toDateTimeString()); // posted before I followed
        $hidden = $this->signal($private);
        $this->trade($other, $theirs, $hidden);

        $rows = collect($this->actingAs($me)->getJson('/api/v1/history')->assertOk()->json('rows'))->keyBy('id');
        $this->assertSame('executed', $rows[$filled]['outcome']);
        $this->assertSame('failed', $rows[$refused]['outcome']);
        $this->assertSame('no_response', $rows[$silent]['outcome']);
        $this->assertSame('no_action', $rows[$nothing]['outcome']);
        $this->assertArrayNotHasKey($chat, $rows->all());       // ignored posts only on request
        $this->assertArrayNotHasKey($before, $rows->all());
        $this->assertArrayNotHasKey($hidden, $rows->all());

        $this->getJson('/api/v1/history?status=ignored')->assertJsonPath('rows.0.id', $chat)->assertJsonPath('rows.0.ignored.title', 'Not copied');
        $this->getJson('/api/v1/history?status=failed')->assertJsonCount(1, 'rows');

        // outcome tabs: counts under the same filters, never counting other customers' signals
        $counts = $this->getJson('/api/v1/history')->json('counts');
        $this->assertSame(['all' => 4, 'executed' => 1, 'failed' => 1, 'skipped' => 0, 'submitted' => 1, 'no_action' => 1, 'ignored' => 1, 'missed' => 1, 'chatter' => 0], $counts);
        $this->assertSame(0, $this->getJson('/api/v1/history?symbol=EURUSD')->json('counts.all'));
        // a filled signal links to the trade it opened
        $this->assertSame(['open' => 1, 'closed' => 0, 'open_profit' => null], $rows[$filled]['positions']);
        $this->assertSame(['open' => 0, 'closed' => 0, 'open_profit' => null], $rows[$nothing]['positions']);

        // detail and replay of another customer's signal: not found, not "forbidden" (no hint it exists)
        $this->getJson("/api/v1/history/{$hidden}")->assertNotFound();
        $this->getJson("/api/v1/history/{$hidden}/replay")->assertNotFound();
        $this->getJson("/api/v1/history/{$before}")->assertNotFound();
    }

    public function test_detail_separates_attempt_response_and_confirmation_with_settings_snapshot(): void
    {
        $me = $this->customer();
        $ch = $this->channel();
        $rule = $this->follow($me, $ch);
        usleep(20000);
        $sig = $this->signal($ch, 'parsed', DB::selectOne('select clock_timestamp() t')->t); // database clock, like the engine
        $this->trade($me, $rule, $sig);
        // settings changed afterwards: history must show the old ones
        usleep(20000);
        $rule->update(['fixed_lots' => 0.5]);

        $d = $this->actingAs($me)->getJson("/api/v1/history/{$sig}")->assertOk();
        $records = collect($d->json('stages'))->pluck('record', 'stage')->all();
        $this->assertSame('attempted', $records['submitted']);
        $this->assertSame('response', $records['response']);
        $this->assertSame('confirmed', $records['confirmed']);
        $this->assertStringContainsString('simulated', collect($d->json('stages'))->firstWhere('stage', 'response')['label']);
        $this->assertTrue($d->json('settings.retained'));
        $this->assertEquals(0.01, $d->json('settings.fixed_lots'));
        $this->assertNotNull($d->json('trace_id'));
        $this->assertStringNotContainsString('credentials', $d->getContent());
    }

    public function test_a_request_without_an_answer_is_never_shown_as_executed(): void
    {
        $me = $this->customer();
        $ch = $this->channel();
        $rule = $this->follow($me, $ch);
        $sig = $this->signal($ch);
        $this->trade($me, $rule, $sig, null);
        $stages = collect($this->actingAs($me)->getJson("/api/v1/history/{$sig}")->json('stages'));
        $this->assertSame('unknown', $stages->firstWhere('stage', 'response')['status']);
        $this->assertNull($stages->firstWhere('stage', 'confirmed'));
    }

    public function test_replay_is_read_only_and_audited(): void
    {
        $me = $this->customer();
        $ch = $this->channel();
        $rule = $this->follow($me, $ch);
        $sig = $this->signal($ch);
        $this->trade($me, $rule, $sig);
        $counts = fn () => [DB::table('trade_intents')->count(), DB::table('orders')->count(), DB::table('positions')->count()];
        $before = $counts();
        $streamsBefore = count($this->streamEvents('trade.intent')) + count($this->streamEvents('config.changed'));

        $this->actingAs($me)->getJson("/api/v1/history/{$sig}/replay")->assertOk()
            ->assertJsonPath('replay.mode', 'read_only')->assertJsonPath('replay.external_actions_possible', false);

        $this->assertSame($before, $counts());
        $this->assertSame($streamsBefore, count($this->streamEvents('trade.intent')) + count($this->streamEvents('config.changed')));
        $this->assertTrue(DB::table('audit_log')->where(['action' => 'history_replayed', 'actor' => $me->id, 'entity_id' => $sig])->exists());
        // replay is GET only: no route accepts a write
        $this->postJson("/api/v1/history/{$sig}/replay")->assertStatus(405);
    }

    public function test_export_contains_only_my_rows_and_is_audited(): void
    {
        $me = $this->customer();
        $other = $this->customer();
        $ch = $this->channel();
        $rule = $this->follow($me, $ch);
        $theirCh = $this->channel('Secret');
        $theirs = $this->follow($other, $theirCh);
        $this->trade($me, $rule, $this->signal($ch));
        $this->trade($other, $theirs, $this->signal($theirCh), 'executed', '9999');

        $csv = $this->actingAs($me)->get('/api/v1/history/export?format=csv&tz=Africa/Nairobi')->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Gold Room', $body);
        $this->assertStringContainsString('Africa/Nairobi', $body);
        $this->assertStringNotContainsString('Secret', $body);
        $this->assertStringNotContainsString('9999', $body);
        $this->assertSame('no-store, private', $csv->headers->get('Cache-Control'));

        $json = json_decode($this->get('/api/v1/history/export?format=json')->assertOk()->streamedContent(), true);
        $this->assertCount(1, $json['rows']);
        $this->assertArrayHasKey('definitions', $json);
        $this->assertSame(2, DB::table('audit_log')->where(['action' => 'history_exported', 'actor' => $me->id])->count());

        $this->get('/api/v1/history/export?from=2020-01-01&to=2026-01-01')->assertStatus(422);
    }

    public function test_health_separates_operations_from_results(): void
    {
        $me = $this->customer();
        $ch = $this->channel();
        $rule = $this->follow($me, $ch);
        $this->trade($me, $rule, $this->signal($ch));
        $this->trade($me, $rule, $this->signal($ch), 'failed');
        $h = $this->actingAs($me)->getJson('/api/v1/health')->assertOk();
        $h->assertJsonPath('pipeline.received', 2)->assertJsonPath('pipeline.filled', 1)->assertJsonPath('pipeline.failed', 1)
            ->assertJsonPath('accounts.0.kind', 'practice')->assertJsonPath('state', 'not_connected');
        $this->assertArrayNotHasKey('profit', $h->json('pipeline'));
    }
}
