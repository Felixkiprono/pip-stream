<?php

namespace Tests\Feature;

use App\Models\User;
use App\Pipstream\IgnoredPost;
use App\Pipstream\Ids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Why a post wasn't copied, in customer words (raw codes stay for admins). */
class IgnoredPostTest extends TestCase
{
    use RefreshDatabase;

    private function addPost(string $ch, string $reason, string $text, int $msg): string
    {
        $id = Ids::new('sig');
        DB::table('signals')->insert(['id' => $id, 'channel_id' => $ch, 'message_id' => $msg, 'status' => 'rejected', 'reason' => $reason,
            'payload' => json_encode(['raw_text' => $text]), 'trace_id' => 'tr_'.$msg, 'created_at' => now()->subMinutes(5)]);

        return $id;
    }

    public function test_customers_can_turn_noise_off_and_admins_see_counts(): void
    {
        $u = $this->customer();
        $ch = Ids::new('ch');
        DB::table('channels')->insert(['id' => $ch, 'tg_chat_id' => 77, 'title' => 'Gold Room', 'parser_profile_id' => 'pp_default']);
        DB::table('subscriptions')->insert(['user_id' => $u->id, 'channel_id' => $ch, 'created_at' => now()->subDay()]);
        $chat = $this->addPost($ch, 'noise_prefilter', 'Good morning traders', 1);
        $nosl = $this->addPost($ch, 'missing_sl', 'XAUUSD BUY 4300 TP 4310', 2);
        $this->addPost($ch, 'photo:low_confidence:missing_sl,implicit_pips', 'GOLD SELL', 3);

        $this->actingAs($u)->getJson('/api/v1/history?status=ignored')->assertJsonCount(3, 'rows')
            ->assertJsonPath('counts.missed', 2)->assertJsonPath('counts.chatter', 1)->assertJsonPath('hide_noise', false);
        $this->getJson('/api/v1/history?status=ignored&ignored=chatter')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $chat);

        $this->putJson('/api/v1/settings', ['hide_noise' => true])->assertOk()->assertJsonPath('hide_noise', true);
        $ids = collect($this->getJson('/api/v1/history?status=ignored')->assertJsonPath('hide_noise', true)->json('rows'))->pluck('id');
        $this->assertNotContains($chat, $ids);
        $this->assertContains($nosl, $ids);   // missed signals always stay visible

        // admin skipped-signals log: counts by reason and channel, raw code kept
        $this->actingAs($u)->getJson('/api/v1/ops-test-console-path/skipped')->assertNotFound();
        $admin = User::forceCreate(['name' => 'A', 'email' => 'adm@example.com', 'password' => 'secret-pass-1', 'role' => 'admin']);
        $r = $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/skipped?days=7')->assertOk();
        $this->assertSame(['posts' => 3, 'parsed' => 0, 'not_copied' => 3, 'missed' => 2, 'chatter' => 1, 'rule_skips' => 0], $r->json('totals'));
        $reasons = collect($r->json('by_reason'))->keyBy('code');
        $this->assertSame(1, $reasons['low_confidence']['n']);
        $this->assertSame(1, $reasons['low_confidence']['photo']);
        $this->assertSame('Not a trade signal', $reasons['noise_prefilter']['title']);
        $this->assertSame(2, $r->json('by_channel.0.missed'));
        $this->getJson('/api/v1/ops-test-console-path/skipped?reason=low_confidence')->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.reason', 'photo:low_confidence:missing_sl,implicit_pips');
        $this->getJson('/api/v1/ops-test-console-path/skipped?group=chatter')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.title', 'Not a trade signal');
    }

    public function test_every_parser_reason_has_a_friendly_title(): void
    {
        $codes = ['empty', 'media_only', 'ignored_pattern', 'info_update', 'noise_prefilter', 'no_symbol', 'conflicting_sides',
            'missing_sl', 'unclassified', 'low_confidence:long_text', 'photo_no_text', 'photo_followup', 'photo_levels_to_follow',
            'photo_missing_sl', 'photo_missing_tp', 'photo_low_confidence', 'photo:noise_prefilter', 'missing_sl:from_photo'];
        foreach ($codes as $c) {
            $e = IgnoredPost::explain($c);
            $this->assertNotSame('Not copied', $e['title'], $c);
            $this->assertStringNotContainsString('_', $e['title'].$e['why'].$e['tip'], $c);
            $this->assertSame($c, $e['code']);
        }
    }

    public function test_noise_reads_as_not_a_trade(): void
    {
        $e = IgnoredPost::explain('noise_prefilter');
        $this->assertSame('Not a trade signal', $e['title']);
        $this->assertTrue($e['not_a_trade']);
        $this->assertFalse(IgnoredPost::explain('missing_sl')['not_a_trade']);
    }

    public function test_the_admin_example_from_a_photo_lists_each_problem(): void
    {
        $e = IgnoredPost::explain('photo:low_confidence:missing_sl,implicit_pips,tp_wrong_side,long_text');
        $this->assertSame('No stop loss given', $e['title']);
        $this->assertTrue($e['from_photo']);
        $this->assertStringStartsWith('The signal was in a picture.', $e['why']);
        $this->assertStringContainsString('no stop loss, a level looked like pips rather than a price, a take profit was on the wrong side of the entry and the post was very long', $e['why']);
        $this->assertStringContainsString('Report', $e['tip']);
    }

    public function test_an_unknown_code_is_still_polite(): void
    {
        $e = IgnoredPost::explain('something_new');
        $this->assertSame('Not copied', $e['title']);
        $this->assertStringNotContainsString('something', $e['why']);
        $this->assertSame('Not copied. We couldn\'t read this post as a trade we could copy safely.', IgnoredPost::line(''));
    }
}
