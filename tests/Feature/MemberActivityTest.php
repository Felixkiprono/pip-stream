<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\User;
use App\Pipstream\Accounts;
use App\Pipstream\Visits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemberActivityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/ops-test-console-path/members';

    private function superadmin(): User
    {
        $u = User::forceCreate(['name' => 'Felix', 'email' => 'sa@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
        app(Accounts::class)->onboard($u, quiet: true);

        return $u;
    }

    private function paper(User $u): string
    {
        return $u->brokerAccounts()->where('connector', 'paper')->value('id');
    }

    /** A member with two copied signals (one with two take profits), one failed order and one skip. */
    private function trader(): User
    {
        $u = $this->customer(['name' => 'Trader', 'email' => 'trader@example.com']);
        $ch = Channel::create(['tg_chat_id' => -100991, 'title' => 'Gold Room', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch->id, 'created_at' => now()->subDays(3)]);
        DB::table('telegram_accounts')->insert(['id' => 'tga_1', 'user_id' => $u->id, 'status' => 'active', 'session_ciphertext' => 'sealed-secret']);
        $b = $this->paper($u);
        foreach ([1 => now()->subDays(2), 2 => now()->subDay(), 3 => now()->subDays(5)] as $n => $at) { // 3 is from before they followed
            DB::table('signals')->insert(['id' => "sig{$n}", 'channel_id' => $ch->id, 'message_id' => $n, 'status' => 'parsed', 'kind' => 'open', 'payload' => '{}', 'created_at' => $at]);
        }
        $pos = fn ($id, $msg, $o) => DB::table('positions')->insert($o + ['id' => $id, 'user_id' => $u->id, 'broker_account_id' => $b, 'channel_id' => $ch->id,
            'source_message_id' => $msg, 'signal_id' => "sig{$msg}", 'ticket' => $id, 'symbol' => 'XAUUSD', 'side' => 'buy', 'volume' => 0.01]);
        $closed = now()->subDay()->startOfMinute();
        $pos('p1', 1, ['status' => 'closed', 'profit' => 10.5, 'opened_at' => now()->subDays(2), 'closed_at' => $closed]);
        $pos('p2', 1, ['status' => 'closed', 'profit' => 2, 'opened_at' => now()->subDays(2), 'closed_at' => $closed]);
        $pos('p3', 2, ['status' => 'open', 'profit' => null, 'opened_at' => now()->subHours(20), 'closed_at' => null]);
        DB::table('orders')->insert([
            ['id' => 'o1', 'intent_id' => 'i1', 'user_id' => $u->id, 'broker_account_id' => $b, 'action' => 'open', 'status' => 'executed', 'symbol' => 'XAUUSD', 'side' => 'buy', 'error' => null],
            ['id' => 'o2', 'intent_id' => 'i2', 'user_id' => $u->id, 'broker_account_id' => $b, 'action' => 'open', 'status' => 'failed', 'symbol' => 'XAUUSD', 'side' => 'buy', 'error' => 'market closed'],
        ]);
        foreach (['max_open_trades', 'no_open_positions'] as $limit) { // the second is a follow-up with nothing to change
            DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $u->id,
                'data' => json_encode(['kind' => 'signal_skipped', 'title' => 'Signal skipped', 'limit' => $limit, 'channel_id' => $ch->id]), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    public function test_superadmin_only_and_customers_only(): void
    {
        $u = $this->customer();
        $admin = User::forceCreate(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass-1', 'role' => 'admin']);
        $paths = ['', '/export', "/{$u->id}", "/{$u->id}/timeline", "/{$u->id}/export"];
        foreach ($paths as $p) {
            $this->actingAs($admin)->getJson(self::URL.$p)->assertForbidden();
            $this->actingAs($u)->getJson(self::URL.$p)->assertNotFound();
        }
        $sa = $this->superadmin();
        $this->actingAs($sa)->getJson(self::URL."/{$admin->id}")->assertNotFound(); // staff are not members
        $this->assertSame([$u->id], array_column($this->getJson(self::URL)->json('members'), 'id'));
        $this->getJson(self::URL.'?tz=Mars/Base')->assertOk(); // an unknown zone falls back to UTC
        $this->getJson(self::URL.'?days=5')->assertUnprocessable();
    }

    public function test_a_visit_grows_while_they_stay_and_a_new_one_starts_after_a_break(): void
    {
        $u = $this->customer();
        $row = fn () => DB::table('member_visits')->where('user_id', $u->id)->orderBy('id')->get();
        $this->freezeSecond();
        $this->actingAs($u)->getJson('/api/v1/home')->assertOk();
        $this->getJson('/api/v1/home');
        $this->assertCount(1, $row());
        $this->travel(6)->minutes();
        $this->actingAs($u->fresh())->getJson('/api/v1/home');
        $this->travel(20)->minutes();
        $this->actingAs($u->fresh())->getJson('/api/v1/home');
        $this->assertCount(1, $row());
        $this->travel(31)->minutes();
        $this->actingAs($u->fresh())->getJson('/api/v1/home');
        $this->assertCount(2, $row());

        $m = $this->actingAs($this->superadmin())->getJson(self::URL.'?days=7')->json('members.0');
        $this->assertSame([2, 26, true], [$m['visits'], $m['minutes'], $m['seen']]);
        $this->assertSame(0, DB::table('member_visits')->where('user_id', '<>', $u->id)->count()); // staff are not tracked

        $this->travel(200)->days();
        $this->artisan('pipstream:prune-security')->assertSuccessful();
        $this->assertCount(0, $row());
    }

    public function test_the_list_counts_each_member(): void
    {
        $u = $this->trader();
        $idle = $this->customer(['name' => 'Idle', 'email' => 'idle@example.com']);
        $r = $this->actingAs($this->superadmin())->getJson(self::URL.'?days=7')->assertOk();
        $m = collect($r->json('members'))->keyBy('id');

        $t = $m[$u->id];
        $this->assertSame([2, 2, 1, 12.5, null], [$t['signals'], $t['trades'], $t['open'], $t['practice'], $t['metatrader']]);
        $this->assertSame([1, 1, true], [$t['failed'], $t['skipped'], $t['has_problem']]);
        $this->assertSame('Connect MetaTrader', $t['next_step']);
        $i = $m[$idle->id];
        $this->assertSame(['Connect Telegram', false, false, 0], [$i['next_step'], $i['seen'], $i['has_problem'], $i['trades']]);
        $this->assertStringNotContainsString('sealed-secret', $r->getContent());

        DB::table('telegram_accounts')->where('user_id', $u->id)->update(['status' => 'error']);
        $this->getJson(self::URL.'?days=1&q=TRADER@')->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.next_step', 'Reconnect Telegram')->assertJsonPath('members.0.telegram_lost', true);
        $this->getJson(self::URL.'?q=%25')->assertJsonCount(0, 'members'); // a % is searched for, not a wildcard
    }

    public function test_one_member_report_and_timeline(): void
    {
        $u = $this->trader();
        Visits::touch($u);
        DB::table('feedback')->insert(['id' => 'fb1', 'user_id' => $u->id, 'category' => 'broker', 'kind' => 'problem', 'message' => 'EA keeps stopping']);
        $sa = $this->superadmin();
        $r = $this->actingAs($sa)->getJson(self::URL."/{$u->id}?days=7&tz=Africa/Nairobi")->assertOk()
            ->assertJsonPath('failures.0', ['reason' => 'market closed', 'n' => 1])->assertJsonCount(1, 'skips')
            ->assertJsonPath('skips.0.reason', 'They reached their open-trade limit')
            ->assertJsonPath('accounts.0.kind', 'practice')->assertJsonPath('channel_list.0.title', 'Gold Room');
        $this->assertCount(7, $r->json('days'));
        $this->assertSame(2, array_sum(array_column($r->json('days'), 'trades')));
        $this->assertSame(1, array_sum(array_column($r->json('days'), 'visits')));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'member_report_viewed')->where('subject_user_id', $u->id)->count());

        $t = collect($this->getJson(self::URL."/{$u->id}/timeline?days=7")->assertOk()->json('entries'));
        $titles = $t->pluck('title');
        foreach (['Opened PipStream', 'Opened BUY XAUUSD', 'Closed BUY XAUUSD +12.50', 'Order failed: open BUY XAUUSD', 'Signal not copied', 'Reported a problem'] as $x) {
            $this->assertContains($x, $titles);
        }
        $this->assertSame(2, $titles->filter(fn ($x) => $x === 'Opened BUY XAUUSD')->count()); // two take profits, one entry
        $this->assertNotContains('Member report viewed', $titles);
        $this->assertSame($t->pluck('at')->sortDesc()->values()->all(), $t->pluck('at')->all());

        $p = collect($this->getJson(self::URL."/{$u->id}/timeline?days=7&show=problems")->json('entries'));
        $this->assertSame(['problems'], $p->pluck('group')->unique()->all());
        $this->assertCount(3, $p);
    }

    public function test_older_pages_repeat_and_skip_nothing(): void
    {
        $u = $this->customer();
        $at = now()->subDay();
        for ($i = 0; $i < 120; $i++) { // sign-ins in groups of three with the same time
            DB::table('login_attempts')->insert(['user_id' => $u->id, 'outcome' => 'failed', 'browser' => "B{$i}", 'os' => 'X', 'created_at' => $at->copy()->subSeconds(intdiv($i, 3))]);
        }
        $this->actingAs($this->superadmin());
        [$seen, $before, $pages] = [[], '', 0];
        do {
            $r = $this->getJson(self::URL."/{$u->id}/timeline?days=7&show=problems".($before ? "&before={$before}" : ''))->assertOk();
            $seen = array_merge($seen, array_column($r->json('entries'), 'note'));
            $before = last($r->json('entries'))['at'];
        } while ($r->json('more') && ++$pages < 10);
        $this->assertCount(120, $seen);
        $this->assertCount(120, array_unique($seen));
    }

    public function test_csv_downloads_are_safe_and_recorded(): void
    {
        $u = $this->trader();
        $u->update(['name' => '=HYPERLINK("http://x")']);
        $this->actingAs($this->superadmin());
        $csv = $this->get(self::URL.'/export?days=30')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('trader@example.com', $csv);
        $one = $this->get(self::URL."/{$u->id}/export?days=7")->assertOk()->streamedContent();
        $this->assertStringContainsString('Closed BUY XAUUSD +12.50', $one);
        $this->assertSame(2, DB::table('audit_log')->whereIn('action', ['member_activity_exported', 'member_timeline_exported'])->count());
    }

    public function test_past_visits_are_pieced_together_when_the_table_is_created(): void
    {
        $u = $this->customer();
        $sa = $this->superadmin();
        $start = now()->subDays(10)->startOfHour();
        foreach ([$u->id, $sa->id] as $id) {
            foreach ([0, 20, 45, 300] as $m) { // three close together, one hours later
                DB::table('login_attempts')->insert(['user_id' => $id, 'outcome' => 'success', 'created_at' => $start->copy()->addMinutes($m)]);
            }
        }
        $m = require database_path('migrations/2026_12_24_000020_member_visits.php');
        $m->down();
        $m->up();
        $rows = DB::table('member_visits')->where('last_at', '<', now()->subDay())->orderBy('started_at')->get();
        $this->assertSame([$u->id, $u->id], $rows->pluck('user_id')->all());
        $this->assertEquals([45, 0], $rows->map(fn ($r) => \Carbon\Carbon::parse($r->started_at)->diffInMinutes($r->last_at))->all());
        $this->assertTrue($rows[0]->estimated);
    }
}
