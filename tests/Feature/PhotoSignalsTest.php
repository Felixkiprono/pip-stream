<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\ParserProfile;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Signals posted as pictures: the admin's review queue, the parser lab with a picture, and the
 *  per-profile photo settings. The OCR itself runs in the engine (engine/tests/test_photo_signals.py). */
class PhotoSignalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_queue_marks_posts_read_from_a_picture(): void
    {
        $ch = Channel::create(['tg_chat_id' => -100881, 'title' => 'Chart Room', 'parser_profile_id' => 'pp_default']);
        DB::table('signals')->insert([
            ['id' => 'sig_p1', 'channel_id' => $ch->id, 'message_id' => 1, 'edit_version' => 0, 'status' => 'rejected',
                'confidence' => 1.0, 'reason' => 'photo_low_confidence', 'payload' => json_encode(['raw_text' => "XAUUSD SELL\nSL 2656",
                    'from_photo' => true, 'ocr_confidence' => 0.61])],
            ['id' => 'sig_p2', 'channel_id' => $ch->id, 'message_id' => 2, 'edit_version' => 0, 'status' => 'rejected',
                'confidence' => 0.1, 'reason' => 'unclassified', 'payload' => json_encode(['raw_text' => 'good morning'])],
        ]);
        $rows = collect($this->actingAs($this->customer(['role' => 'admin']))->getJson('/api/v1/ops-test-console-path/review')
            ->assertOk()->json('rejected'))->keyBy('id');
        $this->assertTrue($rows['sig_p1']['photo']);
        $this->assertEquals(0.61, $rows['sig_p1']['ocr_confidence']);
        $this->assertFalse($rows['sig_p2']['photo']);
        $this->assertNull($rows['sig_p2']['ocr_confidence']);
    }

    public function test_parser_lab_sends_a_picture_to_the_engine(): void
    {
        Http::fake(['*/parse-preview' => Http::sequence()
            ->push(['status' => 'parsed', 'signal' => ['symbol' => 'XAUUSD'], 'ocr' => ['text' => 'XAUUSD SELL', 'confidence' => 0.93]])
            ->push(['detail' => 'That picture could not be read: not an image'], 422)]);
        $admin = $this->customer(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/ops-test-console-path/parse-preview', ['image_b64' => base64_encode('png bytes')])
            ->assertOk()->assertJsonPath('ocr.confidence', 0.93);
        Http::assertSent(fn (HttpRequest $r) => $r['image_b64'] === base64_encode('png bytes') && $r['text'] === '');
        $this->postJson('/api/v1/ops-test-console-path/parse-preview', [])->assertStatus(422);  // text or a picture

        $this->postJson('/api/v1/ops-test-console-path/parse-preview', ['image_b64' => base64_encode('x')])
            ->assertStatus(422)->assertJsonPath('message', 'That picture could not be read: not an image');
    }

    public function test_admin_turns_photo_reading_off_for_a_profile(): void
    {
        $p = ParserProfile::firstOrCreate(['id' => 'pp_default'], ['name' => 'Default', 'config' => []]);
        $this->actingAs($this->customer(['role' => 'admin']))->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}",
            ['read_photos' => false, 'photo_min_confidence' => 0.85])->assertOk();
        $p->refresh();
        $this->assertFalse($p->config['read_photos']);
        $this->assertEquals(0.85, $p->config['photo_min_confidence']);
        $this->putJson("/api/v1/ops-test-console-path/parser-profiles/{$p->id}", ['photo_min_confidence' => 0.1])->assertStatus(422);
    }
}
