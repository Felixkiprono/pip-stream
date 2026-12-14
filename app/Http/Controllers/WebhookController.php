<?php

namespace App\Http\Controllers;

use App\Pipstream\Billing\BillingService;
use App\Pipstream\Bot\BotSettings;
use App\Pipstream\Bot\BotUpdates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class WebhookController extends Controller
{
    /**
     * Payment provider webhooks: /webhooks/billing/{provider}, and /webhooks/paystack (the address
     * Paystack already has). Signature, idempotency, ordering and retries are in BillingService.
     */
    public function billing(Request $r, BillingService $billing, string $provider = 'paystack')
    {
        [$status, $outcome] = $billing->receive($provider, $r);
        abort_if($status === 404, 404);
        abort_if($status === 401, 401);

        return ['ok' => true, 'outcome' => $outcome];
    }

    /**
     * @pip_stream_bot (Telegram Bot API). The secret is in the URL and, when the webhook was set
     * from Admin, also in Telegram's X-Telegram-Bot-Api-Secret-Token header. Always answers 200
     * so Telegram never re-sends an update; each update is handled once (update_id).
     */
    public function telegramBot(Request $r, string $secret, BotUpdates $bot)
    {
        $expected = BotSettings::secret();
        abort_unless($expected && hash_equals($expected, $secret), 404);
        $header = $r->header('X-Telegram-Bot-Api-Secret-Token');
        abort_if($header !== null && ! hash_equals($expected, (string) $header), 404);
        $update = $r->json()->all();
        if (isset($update['update_id']) && ! Cache::add('botupd:'.$update['update_id'], 1, now()->addDay())) {
            return ['ok' => true];
        }
        try {
            $bot->handle($update);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['ok' => true];
    }
}
