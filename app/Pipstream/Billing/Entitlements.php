<?php

namespace App\Pipstream\Billing;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;

/**
 * The one place that decides what a customer may use. Controllers ask this instead of reading
 * plans and subscriptions themselves.
 *
 * States: lifetime | trial | active | canceling (cancelled, paid through the period) | grace (payment
 * failed, within the grace period) | expired | none. When not entitled, the free plan's limits apply
 * (config pipstream.default_plan), with live copying and hosted MetaTrader off.
 *
 * Losing an entitlement only stops new things (new live rules, new brokers). It never closes open
 * positions or removes stop losses or take profits.
 */
class Entitlements
{
    public const FEATURES = ['live', 'hosted_mt'];

    /** Always read fresh from the database: never decide about live money from a cached plan. */
    public function for(User $user): array
    {
        $sub = BillingSubscription::with('plan')->where('user_id', $user->id)->first();

        return self::resolve($sub);
    }

    public static function resolve(?BillingSubscription $sub): array
    {
        $plan = $sub?->plan;
        $state = self::state($sub);
        $entitled = in_array($state, ['lifetime', 'trial', 'active', 'canceling', 'grace'], true);
        $limitsFrom = $entitled && $plan ? $plan : (Plan::find(config('pipstream.default_plan', 'trial')) ?? $plan);

        return [
            'plan' => $plan?->id, 'plan_name' => $plan?->name, 'status' => $sub?->status, 'state' => $state, 'entitled' => $entitled,
            'until' => $sub?->current_period_end, 'grace_until' => $state === 'grace' ? $sub->grace_until : null,
            'review' => $sub?->review_reason,
            'limits' => [
                'brokers' => (int) ($limitsFrom?->max_accounts ?? 1),
                'channels' => $limitsFrom?->max_channels !== null ? (int) $limitsFrom->max_channels : null,
                // real-money accounts confirmed for live copying, and demo ones; brokers = the total
                'live_accounts' => $entitled && $plan?->allow_live ? self::n($plan->max_live_accounts) : 0,
                'demo_accounts' => self::n($limitsFrom?->max_demo_accounts),
                'orders_month' => self::n($limitsFrom?->max_orders_month),
                'live' => $entitled && (bool) $plan?->allow_live,
                'hosted_mt' => $entitled && (bool) $plan?->hosted_mt,
            ],
        ];
    }

    private static function n($v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    public static function state(?BillingSubscription $sub): string
    {
        if (! $sub) {
            return 'none';
        }
        if ($sub->plan_id === 'lifetime' && $sub->status === 'active') {
            return 'lifetime';
        }
        $inPeriod = $sub->current_period_end === null || $sub->current_period_end->isFuture();

        return match (true) {
            $sub->status === 'trialing' && $inPeriod => 'trial',
            $sub->status === 'active' && $inPeriod => $sub->cancel_at_period_end ? 'canceling' : 'active',
            $sub->status === 'past_due' && $sub->grace_until && $sub->grace_until->isFuture() => 'grace',
            default => 'expired',
        };
    }

    public function allows(User $user, string $feature): bool
    {
        return (bool) ($this->for($user)['limits'][$feature] ?? false);
    }

    /** A numeric limit (brokers, channels); null means no limit. */
    public function limit(User $user, string $key): ?int
    {
        return $this->for($user)['limits'][$key] ?? null;
    }
}
