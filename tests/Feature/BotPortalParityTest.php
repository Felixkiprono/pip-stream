<?php

namespace Tests\Feature;

use App\Models\BrokerAccount;
use App\Models\Channel;
use App\Models\CopyRule;
use App\Models\Position;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Notifications\BotLinkCode;
use App\Pipstream\Bot\Bot;
use App\Pipstream\Bot\BotApi;
use App\Pipstream\Bus;
use App\Pipstream\Ids;
use App\Pipstream\Security\LoginSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The customer bot says what the app says (founding members, Practice / Demo / LIVE, health
 * apart from results, activity log, feedback, security) and holds up against misuse: other
 * customers' data, forged buttons, suspended accounts, floods, and the bot token in logs.
 */
class BotPortalParityTest extends TestCase
{
    use RefreshDatabase;

    private int $update = 1;

    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        config(['pipstream.bot_token' => self::TOKEN]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
    }

    // ---------------------------------------------------------------- helpers
    private function calls(string $method = 'sendMessage'): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'api.telegram.org') && str_ends_with($r->url(), '/'.$method))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    private function last(string $method = 'sendMessage'): array
    {
        $c = $this->calls($method);

        return $c ? $c[count($c) - 1] : [];
    }

    private function text(string $method = 'sendMessage'): string
    {
        return (string) ($this->last($method)['text'] ?? '');
    }

    private function buttons(array $call): array
    {
        return collect($call['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
            ->mapWithKeys(fn ($b) => [$b['text'] => $b['callback_data'] ?? $b['url'] ?? null])->all();
    }

    private function hook(array $update)
    {
        return $this->postJson('/webhooks/telegram/test-bot-secret', ['update_id' => $this->update++] + $update)->assertOk();
    }

    private function say(int $chat, string $text)
    {
        return $this->hook(['message' => ['message_id' => 5, 'text' => $text, 'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'first_name' => 'Wanjiru']]]);
    }

    private function tap(int $chat, string $data, ?int $from = null)
    {
        return $this->hook(['callback_query' => ['id' => 'cb'.$this->update, 'data' => $data, 'from' => ['id' => $from ?? $chat, 'first_name' => 'Wanjiru'],
            'message' => ['message_id' => 9, 'chat' => ['id' => $chat, 'type' => 'private']]]]);
    }

    private function linked(int $chat = 4242, array $attrs = []): User
    {
        $u = $this->customer($attrs);
        Bot::link($chat, $u, 'test');

        return $u;
    }

    private function channelFor(User $u, int $tg = -100123, string $title = 'Gold Signals'): Channel
    {
        $acc = TelegramAccount::create(['user_id' => $u->id, 'status' => 'active', 'session_ciphertext' => 'sb1:x']);

        return app(\App\Pipstream\Accounts::class)->follow($u, $acc, $tg, $title, null);
    }

    private function liveAccount(User $u): BrokerAccount
    {
        $b = BrokerAccount::create(['user_id' => $u->id, 'connector' => 'ea_bridge', 'label' => 'Exness', 'symbol_map' => [], 'enabled' => true]);
        app(Bus::class)->redis()->client()->set(config('pipstream.stream_prefix').":eares:{$b->id}:state", json_encode(['demo' => false, 'login' => '5001']));

        return $b;
    }

    private function signal(Channel $c): string
    {
        $id = Ids::new('sig');
        DB::table('signals')->insert(['id' => $id, 'channel_id' => $c->id, 'message_id' => random_int(1, 99999), 'status' => 'parsed', 'kind' => 'open',
            'symbol' => 'XAUUSD', 'side' => 'buy', 'payload' => json_encode(['sl' => 2390, 'tps' => [2410], 'entry' => 2400]),
            'trace_id' => 'tr_'.Str::random(8), 'created_at' => now()->addMinute()]);

        return $id;
    }

    // ---------------------------------------------------------------- the app's words
    public function test_founding_members_see_their_badge_and_are_never_asked_to_pay(): void
    {
        $u = $this->linked();
        $u->forceFill(['founding_number' => 3])->save();
        $this->say(4242, '/plan');
        $this->assertStringContainsString('🏅 Founding Member', $this->text());
        $this->assertStringContainsString('Nothing to pay, no expiry date', $this->text());
        $labels = implode(' ', array_keys($this->buttons($this->last())));
        $this->assertStringNotContainsString('Upgrade', $labels);
        $this->assertStringNotContainsString('Renew', $labels);
        $this->say(4242, '/status');
        $this->assertStringContainsString('Plan: 🏅 Founding Member', $this->text());
        $this->assertStringNotContainsString('free for life', strtolower($this->text()));

        $trial = $this->linked(5151);
        $this->say(5151, '/plan');
        $this->assertStringContainsString('left on your free trial', $this->text());
        $this->assertContains('⭐ Upgrade to Pro in the app', array_keys($this->buttons($this->last())));
    }

    public function test_status_is_system_health_and_profit_keeps_practice_apart_from_live(): void
    {
        $u = $this->linked();
        $ch = $this->channelFor($u);
        $live = $this->liveAccount($u);
        $practice = $u->brokerAccounts()->where('connector', 'paper')->first();
        foreach ([[$practice, 100.0], [$live, -20.0]] as [$acct, $profit]) {
            Position::create(['user_id' => $u->id, 'broker_account_id' => $acct->id, 'channel_id' => $ch->id, 'source_message_id' => 1,
                'signal_id' => 'sig_x', 'ticket' => (string) random_int(1, 9999), 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.1,
                'open_price' => 2350, 'status' => 'closed', 'profit' => $profit, 'closed_at' => now()]);
        }
        $this->say(4242, '📊 Status');
        $t = $this->text();
        $this->assertStringContainsString('system health', $t);
        $this->assertStringContainsString('Posts received', $t);
        $this->assertStringContainsString('🔴 LIVE · real money · Exness', $t);
        $this->assertStringContainsString('🧪 Practice', $t);
        $this->assertStringNotContainsString('+100.00', $t); // no money on the health screen

        $this->say(4242, '💰 Profit');
        $t = $this->text();
        $live = strpos($t, '🔴 LIVE · real money');
        $prac = strpos($t, '🧪 Practice (simulated');
        $this->assertNotFalse($live);
        $this->assertNotFalse($prac);
        $this->assertStringContainsString('−20.00', substr($t, $live, $prac - $live));
        $this->assertStringContainsString('+100.00', substr($t, $prac));
        $this->assertStringNotContainsString('+80.00', $t); // never added together
        $this->assertStringContainsString('Trading is risky', $t);
    }

    public function test_activity_log_and_signal_trace_show_only_your_own_signals(): void
    {
        $u = $this->linked();
        $mine = $this->signal($this->channelFor($u));
        $other = $this->customer();
        $theirs = $this->signal($this->channelFor($other, -100999, 'Secret VIP'));

        $this->say(4242, '🧾 Activity');
        $this->assertStringContainsString('BUY XAUUSD', $this->text());
        $this->assertStringContainsString('Gold Signals', $this->text());
        $this->assertStringNotContainsString('Secret VIP', $this->text());
        $this->assertContains("tr:{$mine}", $this->buttons($this->last()));

        $this->tap(4242, "tr:{$mine}");
        $this->assertStringContainsString('Signal trace', $this->text('editMessageText'));
        $this->assertStringContainsString('Post received from Gold Signals', $this->text('editMessageText'));

        $this->tap(4242, "tr:{$theirs}"); // a forged button for someone else's signal
        $this->assertStringNotContainsString('Secret VIP', $this->text('editMessageText'));
        $this->assertStringContainsString('Activity log', $this->text('editMessageText'));
    }

    public function test_feedback_from_the_bot_reaches_the_team_queue(): void
    {
        $u = $this->linked();
        $this->say(4242, '/feedback');
        $this->assertStringContainsString('Send feedback', $this->text());
        $this->tap(4242, 'fb:idea');
        $this->say(4242, 'Please add a weekly summary');
        $f = DB::table('feedback')->where('user_id', $u->id)->first();
        $this->assertSame('idea', $f->kind);
        $this->assertSame('Please add a weekly summary', $f->message);
        $this->assertSame('telegram-bot', $f->page);
        $this->assertStringContainsString('reference', $this->text());
        $this->assertNull(Bot::chat(4242)->state);

        // a report about someone else's signal does not attach it
        $other = $this->customer();
        $theirs = $this->signal($this->channelFor($other, -100999, 'Secret VIP'));
        $this->tap(4242, "fb:problem:{$theirs}");
        $this->say(4242, 'It did not copy');
        $this->assertStringNotContainsString($theirs, (string) DB::table('feedback')->where('message', 'It did not copy')->value('diagnostics'));
    }

    public function test_settings_screen_is_short_and_replaces_its_older_copy(): void
    {
        $this->linked(4242, ['email' => 'felix@example.com']);
        $this->say(4242, '/settings');
        $this->assertStringContainsString('Connected to f•••x@example.com', $this->text());
        $this->assertStringNotContainsString('felix@example.com', $this->text());
        $this->assertCount(0, $this->calls('deleteMessage'));
        $this->say(4242, '/settings');
        $this->assertCount(1, $this->calls('deleteMessage'));
        $this->assertSame(77, $this->last('deleteMessage')['message_id']);
        $this->assertContains('m:security', $this->buttons($this->last()));
    }

    public function test_security_screen_lists_sign_ins_without_passwords(): void
    {
        $u = $this->linked();
        DB::table('login_attempts')->insert(['user_id' => $u->id, 'outcome' => 'failed', 'ip' => '10.0.0.1', 'browser' => 'Safari', 'os' => 'iOS',
            'city' => 'Nairobi', 'country' => 'KE', 'created_at' => now()]);
        $this->say(4242, '/security');
        $this->assertStringContainsString('❌ Wrong password', $this->text());
        $this->assertStringContainsString('Nairobi', $this->text());
        $this->assertContains('sec:lock', $this->buttons($this->last()));
    }

    // ---------------------------------------------------------------- misuse
    public function test_buttons_cannot_touch_another_customers_channels(): void
    {
        $a = $this->linked(1001);
        $ch = $this->channelFor($a);
        $this->linked(2002);
        foreach (["ce:{$ch->id}:0", "cs:{$ch->id}:bold", "cq:{$ch->id}:1", "cux:{$ch->id}"] as $forged) {
            $this->tap(2002, $forged);
        }
        $rule = CopyRule::where('user_id', $a->id)->where('channel_id', $ch->id)->first();
        $this->assertTrue($rule->enabled);
        $this->assertFalse((bool) ($rule->limits['confirm_first'] ?? false));
        $this->assertTrue(DB::table('subscriptions')->where(['user_id' => $a->id, 'channel_id' => $ch->id])->exists());
    }

    public function test_a_button_press_from_someone_else_or_a_group_is_ignored(): void
    {
        $u = $this->linked(4242);
        $this->tap(4242, 'p:1', from: 999); // forwarded/forged: pressed by a different Telegram user
        $this->assertFalse((bool) $u->fresh()->kill_switch);
        $this->hook(['callback_query' => ['id' => 'g1', 'data' => 'p:1', 'from' => ['id' => 4242],
            'message' => ['message_id' => 9, 'chat' => ['id' => 4242, 'type' => 'group']]]]);
        $this->assertFalse((bool) $u->fresh()->kill_switch);
        $this->tap(4242, 'p:1');
        $this->assertTrue((bool) $u->fresh()->kill_switch);
    }

    public function test_a_suspended_account_cannot_act_from_the_bot(): void
    {
        $u = $this->linked(4242);
        $u->forceFill(['status' => 'suspended'])->save();
        $this->say(4242, '⏸ Pause copying');
        $this->assertStringContainsString('suspended', $this->text());
        $this->tap(4242, 'p:1');
        $this->tap(4242, 'ca:yes');
        $this->assertFalse((bool) $u->fresh()->kill_switch);
        $this->assertCount(0, $this->streamEvents('user.command'));
    }

    public function test_floods_are_dropped(): void
    {
        $this->linked();
        for ($i = 0; $i < 35; $i++) {
            $this->say(4242, '/help');
        }
        $this->assertCount(30, array_filter($this->calls(), fn ($c) => str_contains((string) $c['text'], 'Need help?')));
    }

    public function test_link_codes_to_one_email_are_limited_and_the_old_chat_is_told(): void
    {
        Notification::fake();
        $u = $this->customer(['email' => 'wanjiru@example.com']);
        foreach ([601, 602, 603, 604] as $chat) {
            $this->tap($chat, 'link');
            $this->say($chat, 'wanjiru@example.com');
            $this->assertStringContainsString('If wanjiru@example.com has a PipStream account', $this->text()); // same answer every time
        }
        Notification::assertSentToTimes($u, BotLinkCode::class, 3);

        Bot::link(700, $u, 'test');
        Bot::link(701, $u, 'test');
        $told = collect($this->calls())->firstWhere('chat_id', 700);
        $this->assertStringContainsString('connected to a different Telegram chat', $told['text']);
        $this->assertSame(701, Bot::chatOf($u));
    }

    public function test_webhook_needs_the_secret_in_the_url_and_a_matching_header(): void
    {
        $u = ['update_id' => 1, 'message' => ['message_id' => 1, 'text' => '/help', 'chat' => ['id' => 1, 'type' => 'private'], 'from' => ['id' => 1]]];
        $this->postJson('/webhooks/telegram/wrong', $u)->assertNotFound();
        $this->postJson('/webhooks/telegram/test-bot-secret', $u, ['X-Telegram-Bot-Api-Secret-Token' => 'nope'])->assertNotFound();
        $this->assertCount(0, $this->calls());
    }

    public function test_the_bot_token_never_appears_in_an_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'));
        try {
            BotApi::make()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);
            $this->fail('expected an error');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            $this->assertStringContainsString('[token]', $e->getMessage());
        }
        $this->assertStringNotContainsString('AAAAAAAAAAAAAAAAAAAA', BotApi::redact('https://api.telegram.org/bot987654:'.str_repeat('A', 35).'/getMe'));
    }

    // ---------------------------------------------------------------- "It wasn't me" ends every session
    public function test_it_wasnt_me_signs_out_browsers_including_ones_from_before_session_tracking(): void
    {
        Notification::fake();
        $u = $this->linked();
        $this->actingAs($u)->getJson('/api/v1/home')->assertOk(); // a browser that was signed in before the tap
        $this->assertSame(1, DB::table('login_sessions')->where('user_id', $u->id)->whereNull('ended_at')->count());

        $this->tap(4242, 'sec:lock');
        $this->tap(4242, 'sec:yes');
        $this->assertSame(0, DB::table('login_sessions')->where('user_id', $u->id)->whereNull('ended_at')->count());
        $this->assertNotNull($u->fresh()->sessions_revoked_at);
        Notification::assertSentTo($u, \App\Notifications\SecurityNotice::class);

        // the tracked browser is out on its next request
        $this->getJson('/api/v1/home')->assertUnauthorized();
        // a session with no ps_sid at all (signed in before tracking existed) is out too
        $this->flushSession();
        $this->actingAs($u->fresh())->getJson('/api/v1/home')->assertUnauthorized();
        // a ps_sid whose row was pruned is out
        $this->flushSession();
        $this->actingAs($u->fresh())->withSession([LoginSessions::KEY => 'gone'])->getJson('/api/v1/home')->assertUnauthorized();
    }

    public function test_a_fresh_sign_in_after_it_wasnt_me_works(): void
    {
        $u = $this->customer(['email' => 'w@example.com']);
        LoginSessions::revokeAll($u, 'revoked_all');
        $this->postJson('/api/v1/auth/login', ['email' => 'w@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->getJson('/api/v1/home')->assertOk();
    }
}
