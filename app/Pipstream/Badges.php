<?php

namespace App\Pipstream;

use App\Models\User;
use App\Pipstream\Billing\Entitlements;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The badges a customer carries, everywhere the same (app sidebar, Plan & billing, admin, the bot):
 * founding | lifetime | max | pro | early_access (an open request for a paid plan) | hosting (on the hosted
 * MetaTrader waiting list). Paid-plan badges show only while that plan gives access.
 */
class Badges
{
    public const LABELS = [
        'founding' => 'Founding Member', 'lifetime' => 'Lifetime', 'max' => 'Max', 'pro' => 'Pro',
        'early_access' => 'Early access', 'hosting' => 'Hosting waitlist',
    ];

    public const EMOJI = ['founding' => '🏅', 'lifetime' => '♾️', 'max' => '💎', 'pro' => '⭐', 'early_access' => '🎟️', 'hosting' => '🖥️'];

    private const EARLY_OPEN = ['pending', 'contacted', 'invited'];

    private const HOSTING_OPEN = ['pending', 'waitlist', 'contacted', 'invited'];

    public static function for(User $u): array
    {
        return self::forMany(collect([$u]))[$u->id] ?? [];
    }

    /** @param Collection<int, User> $users  @return array<string, list<array{key: string, label: string, detail?: string}>> */
    public static function forMany(Collection $users): array
    {
        $ids = $users->pluck('id');
        $emails = $users->pluck('email')->map(fn ($e) => strtolower((string) $e));
        $early = DB::table('access_requests')->whereIn('status', self::EARLY_OPEN)
            ->where(fn ($q) => $q->whereIn('user_id', $ids)->orWhereIn('email', $emails))
            ->orderBy('created_at')->get(['user_id', 'email', 'plan_id', 'status']);
        $plans = DB::table('plans')->pluck('name', 'id');
        $hosting = DB::table('hosting_requests')->whereIn('user_id', $ids)->whereIn('status', self::HOSTING_OPEN)->pluck('user_id')->flip();
        $out = [];
        foreach ($users as $u) {
            $u->loadMissing('billing.plan');
            $b = [];
            $state = Entitlements::state($u->billing);
            if ($u->founding_number) {
                $b[] = ['key' => 'founding', 'label' => self::LABELS['founding']];
            } elseif ($state === 'lifetime') {
                $b[] = ['key' => 'lifetime', 'label' => self::LABELS['lifetime']];
            } elseif (in_array($state, ['active', 'canceling', 'grace'], true) && ($u->billing->plan?->price_cents ?? 0) > 0) {
                $key = $u->billing->plan_id === 'max' ? 'max' : 'pro';
                $b[] = ['key' => $key, 'label' => $u->billing->plan->name];
            }
            $req = $early->first(fn ($r) => $r->user_id === $u->id || $r->email === strtolower((string) $u->email));
            if ($req && ! in_array($state, ['lifetime'], true) && ! $u->founding_number) {
                $b[] = ['key' => 'early_access', 'label' => self::LABELS['early_access'],
                    'detail' => ($plans[$req->plan_id] ?? $req->plan_id).($req->status === 'invited' ? ' · invited' : '')];
            }
            if (isset($hosting[$u->id])) {
                $b[] = ['key' => 'hosting', 'label' => self::LABELS['hosting']];
            }
            $out[$u->id] = $b;
        }

        return $out;
    }

    /** "🏅 Founding Member · 🎟️ Early access (Max)" for the bot. */
    public static function line(User $u): string
    {
        return collect(self::for($u))->map(fn ($b) => self::EMOJI[$b['key']].' '.$b['label'].(isset($b['detail']) ? " ({$b['detail']})" : ''))->implode(' · ');
    }
}
