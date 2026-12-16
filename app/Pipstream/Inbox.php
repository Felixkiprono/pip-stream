<?php

namespace App\Pipstream;

use App\Models\User;
use App\Notifications\InboxMessage;
use Illuminate\Database\Eloquent\Builder;

/** Who an Admin → Inbox message can go to, and the system notices the app writes itself. */
final class Inbox
{
    public const AUDIENCES = [
        'all' => 'Every active customer',
        'founding' => 'Founding members',
        'trial' => 'On a free trial',
        'paid' => 'Paying customers',
        'ended' => 'Plan or trial ended',
        'inactive' => 'Not seen in the app for 7+ days',
        'bot' => 'Connected the Telegram bot',
    ];

    /** Active accounts in a group, or the one customer. */
    public static function audience(string $audience, ?string $userId = null): Builder
    {
        $q = User::query()->where('status', 'active');
        if ($audience === 'one') {
            return $q->where('id', $userId);
        }
        match ($audience) {
            'founding' => $q->whereNotNull('founding_number'),
            'trial' => $q->whereHas('billing', fn ($b) => $b->where('status', 'trialing')),
            'paid' => $q->whereHas('billing', fn ($b) => $b->where('status', 'active')->whereHas('plan', fn ($p) => $p->where('price_cents', '>', 0))),
            'ended' => $q->whereHas('billing', fn ($b) => $b->where('plan_id', '<>', 'lifetime')->whereNotNull('current_period_end')->where('current_period_end', '<', now())),
            'inactive' => $q->where(fn ($w) => $w->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(7))),
            'bot' => $q->whereIn('id', fn ($s) => $s->from('notification_prefs')->select('user_id')->where('channel', 'telegram_bot')->whereNotNull('address')),
            default => null,
        };

        return $q;
    }

    /** The first thing in a new customer's Inbox: where the setup guide is. */
    public static function welcome(User $user): void
    {
        $user->notify(new InboxMessage('Welcome to PipStream',
            "Here's the short version of getting set up:\n\n1. Connect your Telegram so PipStream can read the channels you follow.\n2. Pick a channel and a copy style.\n3. Try it on the practice account first, then add your broker when you're ready.\n\nThe setup guide walks through each step in about two minutes. Messages from the PipStream team land here too.",
            '/app/guide', 'Open the setup guide', false, null, 'notice'));
    }
}
