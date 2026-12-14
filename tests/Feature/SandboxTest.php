<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SandboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_decodes_a_post_in_plain_words_and_never_trades(): void
    {
        Http::fake(['*/parse-preview' => Http::sequence()
            ->push(['status' => 'parsed', 'signal' => ['kind' => 'open', 'symbol' => 'XAUUSD', 'side' => 'buy',
                'entry' => ['type' => 'range', 'from' => 2348, 'to' => 2350], 'sl' => 2340, 'tps' => [2360, 2375], 'confidence' => 0.93]])
            ->push(['status' => 'rejected', 'reason' => 'no_symbol', 'confidence' => 0.1])]);
        $u = $this->customer();
        $before = [DB::table('signals')->count(), DB::table('positions')->count()];

        $this->actingAs($u)->postJson('/api/v1/sandbox/decode', ['text' => "XAUUSD BUY 2348-2350\nSL 2340\nTP 2360 / 2375"])->assertOk()
            ->assertJsonPath('status', 'parsed')->assertJsonPath('traded', false)
            ->assertJsonPath('line', 'BUY XAUUSD · entry 2348–2350 · SL 2340 · TP 2360 / 2375');
        $this->postJson('/api/v1/sandbox/decode', ['text' => 'Good morning traders'])->assertOk()
            ->assertJsonPath('status', 'rejected')->assertJsonPath('reason', 'no symbol');

        // only the text goes to the engine's pure preview, and nothing is stored or traded
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/parse-preview') && ! isset($r->data()['channel_id']));
        $this->assertSame($before, [DB::table('signals')->count(), DB::table('positions')->count()]);
    }

    public function test_channel_wording_only_for_followed_channels_and_needs_sign_in(): void
    {
        Http::fake(['*/parse-preview' => Http::response(['status' => 'rejected', 'reason' => 'x'])]);
        $this->postJson('/api/v1/sandbox/decode', ['text' => 'x'])->assertUnauthorized();
        $this->actingAs($this->customer())->postJson('/api/v1/sandbox/decode', ['text' => 'x', 'channel_id' => 'someone-elses'])->assertNotFound();
        $this->postJson('/api/v1/sandbox/decode', ['text' => ''])->assertUnprocessable();
    }

    public function test_engine_down_is_a_clear_503(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $this->actingAs($this->customer())->postJson('/api/v1/sandbox/decode', ['text' => 'EURUSD SELL'])->assertStatus(503);
    }
}
