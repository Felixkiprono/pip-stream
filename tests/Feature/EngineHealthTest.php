<?php

namespace Tests\Feature;

use App\Pipstream\EngineHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EngineHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_shows_engine_up_down_and_older_code(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $site = EngineHealth::siteCode();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $site);
        $up = ['intake' => ['ok' => true, 'seconds_ago' => 2], 'risk' => ['ok' => true, 'seconds_ago' => 1], 'executor' => ['ok' => true, 'seconds_ago' => 3]];

        Http::fake(['*/health' => Http::sequence()
            ->push(['ok' => true, 'code' => $site, 'workers' => $up])
            ->push(['ok' => true, 'code' => 'abcdefabcdef', 'workers' => $up])
            ->push(['ok' => false, 'code' => $site, 'workers' => ['risk' => ['ok' => false, 'seconds_ago' => null]] + $up], 503)
            ->pushFailedConnection()]);
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/system')->assertOk()
            ->assertJsonPath('engine.ok', true)->assertJsonPath('engine.same_code', true);
        $this->getJson('/api/v1/ops-test-console-path/system')->assertJsonPath('engine.same_code', false);   // older engine code
        $this->getJson('/api/v1/ops-test-console-path/system')->assertJsonPath('engine.reachable', true)->assertJsonPath('engine.ok', false);
        $this->getJson('/api/v1/ops-test-console-path/system')->assertJsonPath('engine.reachable', false);
    }

    public function test_engine_test_button_reports_each_step_and_the_last_crash(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $p = config('pipstream.stream_prefix');
        $redis = app(\App\Pipstream\Bus::class)->redis()->client();
        $redis->set("{$p}:health:engine", (string) microtime(true));
        $redis->set("{$p}:health:engine:status", json_encode(['started_at' => microtime(true) - 60, 'database' => 'pgsql:5432 (from DATABASE_URL)',
            'redis' => 'redis:6379 (from REDIS_URL)', 'notes' => [], 'waiting' => null, 'workers' => []]));
        $redis->set("{$p}:health:engine:lasterror", json_encode(['worker' => 'risk', 'code' => 1, 'at' => microtime(true) - 120,
            'tail' => ['Traceback (most recent call last):', 'ConnectionRefusedError: [Errno 111]']]));
        $up = ['intake' => ['ok' => true, 'seconds_ago' => 2], 'risk' => ['ok' => true, 'seconds_ago' => 1], 'executor' => ['ok' => true, 'seconds_ago' => 3]];

        config(['pipstream.engine_url' => 'http://127.0.0.1:8001']);
        Http::fake(['*/health' => Http::response(['ok' => true, 'code' => EngineHealth::siteCode(), 'workers' => $up]),
            '*/parse-preview' => Http::response(['status' => 'parsed', 'signal' => ['symbol' => 'XAUUSD', 'side' => 'buy']])]);
        $res = $this->actingAs($admin)->postJson('/api/v1/ops-test-console-path/system/engine-test')->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('last_error.worker', 'risk')->assertJsonPath('last_error.ago', '2 min');
        $this->assertContains('Parse a test signal', array_column($res->json('steps'), 'name'));
        $this->assertContains('pgsql:5432 (from DATABASE_URL)', array_column($res->json('steps'), 'detail'));

        // the engine waits for Postgres and says why; a stray local setting shows as a warning
        $redis->set("{$p}:health:engine:status", json_encode(['started_at' => microtime(true) - 60, 'database' => '127.0.0.1:55432 (from PS_DATABASE_URL)',
            'redis' => 'redis:6379 (from REDIS_URL)', 'notes' => ['ignored PS_DATABASE_URL (127.0.0.1:55432): ...'],
            'waiting' => 'Postgres at pgsql:5432 (from DATABASE_URL): connection refused (nothing listens there)', 'workers' => []]));
        $this->postJson('/api/v1/ops-test-console-path/system/engine-test')->assertJsonPath('ok', false)
            ->assertJsonPath('summary', fn ($s) => str_starts_with($s, 'Postgres: waiting: Postgres at pgsql:5432'));
        $redis->del("{$p}:health:engine:status");

        config(['pipstream.engine_url' => 'http://engine-missing.invalid:8001']);
        $this->postJson('/api/v1/ops-test-console-path/system/engine-test')->assertOk()->assertJsonPath('ok', false)
            ->assertJsonPath('summary', fn ($s) => str_contains($s, 'No service named "engine-missing.invalid"'));

        $redis->del("{$p}:health:engine", "{$p}:health:engine:lasterror");
        $this->postJson('/api/v1/ops-test-console-path/system/engine-test')->assertJsonPath('steps.0.state', 'fail')
            ->assertJsonPath('steps.0.detail', fn ($s) => str_contains($s, 'never reported'));
    }

    public function test_admin_downloads_a_test_report(): void
    {
        $this->actingAs($this->customer())->getJson('/api/v1/ops-test-console-path/system/test-report')->assertNotFound();
        Http::fake(['*' => Http::response([], 500)]);
        $u = $this->customer();
        $ch = \App\Models\Channel::create(['tg_chat_id' => -100992, 'title' => 'FX Desk', 'parser_profile_id' => 'pp_default']);
        \DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id]);
        $this->actingAs($u)->putJson("/api/v1/channels/{$ch->id}/rule", ['style' => 'fixed', 'fixed_lots' => 0.03])->assertOk();
        $rule = \DB::table('copy_rules')->where('user_id', $u->id)->first();
        $this->assertEquals(0.03, (float) $rule->fixed_lots);
        \DB::table('signals')->insert(['id' => 'sig1', 'channel_id' => $ch->id, 'message_id' => 5, 'status' => 'parsed', 'kind' => 'open',
            'payload' => json_encode(['raw_text' => 'XAUUSD BUY NOW', 'levels_pending' => true])]);
        \DB::table('trade_intents')->insert(['id' => 'i1', 'idempotency_key' => 'k1', 'copy_rule_id' => $rule->id, 'user_id' => $u->id,
            'broker_account_id' => $rule->broker_account_id, 'signal_id' => 'sig1', 'action' => 'open',
            'payload' => json_encode(['symbol' => 'XAUUSDm', 'side' => 'buy', 'volume' => 0.01, 'sl' => 3748.0]), 'expires_at' => now()->addMinute()]);
        \DB::table('orders')->insert(['id' => 'o1', 'intent_id' => 'i1', 'user_id' => $u->id, 'broker_account_id' => $rule->broker_account_id,
            'action' => 'open', 'status' => 'executed', 'ticket' => '77', 'price' => 3758.1]);
        \DB::table('positions')->insert(['id' => 'p1', 'user_id' => $u->id, 'broker_account_id' => $rule->broker_account_id, 'channel_id' => $ch->id,
            'source_message_id' => 5, 'signal_id' => 'sig1', 'ticket' => '77', 'symbol' => 'XAUUSDm', 'side' => 'buy', 'volume' => 0.01, 'sl' => 3748.0]);
        $u->notify(new \App\Notifications\TradeAlert('levels_missing', 'No SL/TP from the channel', 'BUY XAUUSD: ...'));

        $res = $this->actingAs($this->customer(['role' => 'admin']))->get('/api/v1/ops-test-console-path/system/test-report?hours=3')->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $res->assertJsonStructure(['report', 'since', 'counts', 'posts', 'intents', 'positions', 'alerts', 'copy_rules', 'channels'])
            ->assertJsonPath('posts.0.text', 'XAUUSD BUY NOW')->assertJsonPath('intents.0.order.ticket', '77')
            ->assertJsonPath('intents.0.sl', 3748)->assertJsonPath('positions.0.ticket', '77')
            ->assertJsonPath('copy_rules.0.limits', fn ($l) => is_array($l));
        $this->assertGreaterThanOrEqual(0, $res->json('counts.alerts'));
    }
}
