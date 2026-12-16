<?php

namespace App\Http\Controllers;

use App\Pipstream\Bot\BotScreens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The customer Sandbox: paste a post and see how PipStream reads it.
 *
 * Only calls the engine's parse-preview, a pure function of its input: nothing is stored,
 * published or traded, whatever the customer's accounts or settings are.
 */
class SandboxController extends Controller
{
    public function decode(Request $r)
    {
        $d = $r->validate(['text' => ['required', 'string', 'max:2000'], 'channel_id' => ['nullable', 'string']]);
        // read it the way one of your own channels posts (its wording), only for channels you follow
        $channel = null;
        if (! empty($d['channel_id'])) {
            abort_unless(DB::table('subscriptions')->where(['user_id' => $r->user()->id, 'channel_id' => $d['channel_id']])->exists(), 404);
            $channel = $d['channel_id'];
        }
        try {
            $res = Http::timeout(6)->post(rtrim(config('pipstream.engine_url'), '/').'/parse-preview',
                array_filter(['text' => $d['text'], 'channel_id' => $channel]));
        } catch (Throwable) {
            abort(503, 'The signal reader is not reachable right now. Please try again in a minute.');
        }
        abort_unless($res->successful(), 503, 'The signal reader is not reachable right now. Please try again in a minute.');

        if ($res->json('status') === 'parsed') {
            $s = (array) $res->json('signal');

            return ['status' => 'parsed', 'line' => BotScreens::signalLine($s), 'signal' => $s,
                'confidence' => isset($s['confidence']) ? (float) $s['confidence'] : null, 'traded' => false];
        }

        $e = \App\Pipstream\IgnoredPost::explain((string) ($res->json('reason') ?? ''));

        return ['status' => 'rejected', 'reason' => str_replace('_', ' ', (string) ($res->json('reason') ?? 'not a signal')),
            'title' => $e['title'], 'why' => $e['why'], 'tip' => $e['tip'],
            'confidence' => $res->json('confidence'), 'traded' => false];
    }
}
