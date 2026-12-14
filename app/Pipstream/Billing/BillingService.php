<?php

namespace App\Pipstream\Billing;

use App\Models\AuditLog;
use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\Connected;
use App\Notifications\TradeAlert;
use App\Pipstream\Accounts;
use App\Pipstream\Bus;
use App\Pipstream\Ids;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Core subscription logic, the same for every provider.
 *
 * - Off (BILLING_ENABLED=false): no checkout; verified webhooks are stored as 'pending' and applied
 *   later by retry() once billing is on.
 * - Webhooks: signature first, then one row per provider event (unique), so a repeat is a no-op.
 *   An event older than the last one applied to a subscription never changes its status.
 * - Access changes only here, from verified events. Nothing here closes a trade or removes a stop:
 *   losing a paid plan stops new copies at most; open positions are always left alone.
 */
class BillingService
{
    public function __construct(private Bus $bus) {}

    public function enabled(): bool
    {
        return (bool) config('billing.enabled');
    }

    public function provider(?string $name = null): ?BillingProvider
    {
        $name ??= (string) config('billing.provider');
        $class = config("billing.providers.$name");

        return $class ? app($class) : null;
    }

    /** A working checkout button may be shown. */
    public function checkoutAvailable(): bool
    {
        return $this->enabled() && (bool) $this->provider()?->configured();
    }

    public function checkout(User $user, Plan $plan): CheckoutSession
    {
        abort_if($plan->price_cents <= 0, 422, 'This plan is free.');
        abort_if(Accounts::isLifetime($user), 422, 'You are a Lifetime member: every feature is already yours, free.');
        abort_unless($this->checkoutAvailable(), 503, 'Payments are not open yet.');

        // the return page only shows "we're confirming your payment"; the webhook grants access
        return $this->provider()->createCheckout($user, $plan, url('/app/billing?returned=1'));
    }

    // ------------------------------------------------------------------ webhooks

    /** @return array{0: int, 1: string} HTTP status and outcome */
    public function receive(string $providerName, Request $r): array
    {
        $provider = array_key_exists($providerName, (array) config('billing.providers')) ? $this->provider($providerName) : null;
        if (! $provider || ! $provider->configured()) {
            return [404, 'unknown_provider'];
        }
        if (! $provider->verifyWebhook($r)) {
            AuditLog::record($providerName, 'billing_webhook_rejected', 'billing_event', null, ['reason' => 'bad_signature'], outcome: 'denied');

            return [401, 'bad_signature'];
        }
        $payload = $r->json()->all();
        $ev = $provider->parseWebhook($payload);
        $id = DB::table('billing_events')->insertOrIgnore([
            'provider' => $providerName, 'event_id' => mb_substr($ev->id, 0, 190), 'type' => mb_substr($ev->type, 0, 80), 'kind' => $ev->kind,
            'user_id' => $ev->userId, 'payload' => json_encode($payload), 'occurred_at' => $ev->occurredAt,
            'status' => $ev->kind === BillingEvent::IGNORED ? 'ignored' : 'pending', 'received_at' => now(),
        ]);
        if (! $id) {
            return [200, 'duplicate'];
        }
        if ($ev->kind === BillingEvent::IGNORED) {
            return [200, 'ignored'];
        }
        if (! $this->enabled()) {
            return [200, 'held'];   // kept: applied by pipstream:billing-retry once billing is on
        }
        $row = DB::table('billing_events')->where('provider', $providerName)->where('event_id', mb_substr($ev->id, 0, 190))->first();

        return [200, $this->process($row)];
    }

    /** Apply one stored event. Safe to call again: payments are keyed on their reference. */
    public function process(object $row): string
    {
        $provider = $this->provider($row->provider);
        $ev = $provider->parseWebhook(json_decode($row->payload, true) ?? []);
        DB::table('billing_events')->where('id', $row->id)->increment('attempts');
        try {
            $outcome = DB::transaction(fn () => $this->apply($ev, $row->provider));
            DB::table('billing_events')->where('id', $row->id)->update([
                'status' => $outcome === 'processed' ? 'processed' : 'ignored',
                'error' => $outcome === 'processed' ? null : $outcome, 'processed_at' => now()]);

            return $outcome;
        } catch (Throwable $e) {
            report($e);
            DB::table('billing_events')->where('id', $row->id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            return 'failed';
        }
    }

    /** Held events (billing was off) and failed ones under the attempt limit, oldest first. */
    public function retry(int $limit = 100): array
    {
        if (! $this->enabled()) {
            return ['skipped' => 'billing is off'];
        }
        $rows = DB::table('billing_events')
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($w) => $w->where('status', 'failed')->where('attempts', '<', (int) config('billing.max_attempts'))))
            ->orderByRaw('coalesce(occurred_at, received_at)')->limit($limit)->get();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->event_id] = $this->process($row);
        }

        return $out;
    }

    /** The state change for one event. Returns 'processed' or why it was ignored. */
    public function apply(BillingEvent $ev, string $provider): string
    {
        if (! $ev->userId || ! User::whereKey($ev->userId)->exists()) {
            return 'unknown_user';
        }
        $sub = BillingSubscription::where('user_id', $ev->userId)->lockForUpdate()->first();
        $at = $ev->occurredAt ?? CarbonImmutable::now();
        $stale = $sub?->last_event_at && $at->lt($sub->last_event_at);

        switch ($ev->kind) {
            case BillingEvent::PAYMENT_SUCCEEDED:
                return $this->paid($ev, $provider, $sub, $at);

            case BillingEvent::PAYMENT_FAILED:
                $paid = $sub && $sub->plan_id !== 'lifetime' && $sub->provider === $provider && $sub->status === 'active';
                if ($paid && ! $stale) {
                    $sub->forceFill(['status' => 'past_due', 'grace_until' => $sub->grace_until ?? now()->addDays((int) config('billing.grace_days')),
                        'last_event_at' => $at])->save();
                    $this->changed($sub);
                }
                AuditLog::record($provider, 'payment_failed', 'user', $ev->userId, ['reference' => $ev->reference, 'event' => $ev->type]);
                $u = User::find($ev->userId);
                DB::afterCommit(fn () => Accounts::safely(fn () => $u->notify(new TradeAlert('payment_failed', 'Your payment didn\'t go through',
                    'Your plan payment failed, so it was not renewed. Try again in PipStream → Plan and billing.'))));

                return 'processed';

            case BillingEvent::SUBSCRIPTION_CANCELED:
                if (! $sub || $sub->provider !== $provider || $stale) {
                    return $stale ? 'stale' : 'no_subscription';
                }
                // keeps paid features until the end of the period already paid for
                $sub->forceFill(['cancel_at_period_end' => true, 'canceled_at' => $at, 'last_event_at' => $at])->save();
                AuditLog::record($provider, 'subscription_canceled', 'user', $ev->userId, ['until' => $sub->current_period_end?->toIso8601String()]);

                return 'processed';

            case BillingEvent::REFUNDED:
            case BillingEvent::CHARGEBACK:
                $inv = $ev->reference ? DB::table('invoices')->where('provider', $provider)->where('provider_ref', $ev->reference)->first() : null;
                if ($inv) {
                    $refunded = min($inv->amount_cents, $inv->refunded_cents + (int) ($ev->amountCents ?? $inv->amount_cents));
                    DB::table('invoices')->where('id', $inv->id)->update([
                        'refund_status' => $ev->kind === BillingEvent::CHARGEBACK ? 'chargeback' : ($refunded >= $inv->amount_cents ? 'full' : 'partial'),
                        'refunded_cents' => $refunded, 'refunded_at' => $at]);
                }
                // never revoked automatically: a person reviews refunds and chargebacks (Admin → Customers)
                if ($sub) {
                    $sub->forceFill(['review_reason' => $ev->kind === BillingEvent::CHARGEBACK ? 'chargeback' : 'refund'])->save();
                }
                AuditLog::record($provider, $ev->kind === BillingEvent::CHARGEBACK ? 'payment_chargeback' : 'payment_refunded', 'user', $ev->userId,
                    ['reference' => $ev->reference, 'amount_cents' => $ev->amountCents]);

                return 'processed';
        }

        return 'ignored';
    }

    private function paid(BillingEvent $ev, string $provider, ?BillingSubscription $sub, CarbonImmutable $at): string
    {
        $plan = $ev->planId ? Plan::find($ev->planId) : null;
        if (! $plan || ! $ev->reference) {
            return 'unknown_plan';
        }
        $days = (int) (config('billing.period_days')[$plan->interval ?? 'month'] ?? 30);
        $inserted = DB::table('invoices')->insertOrIgnore(['id' => Ids::new('inv'), 'user_id' => $ev->userId, 'plan_id' => $plan->id,
            'amount_cents' => (int) $ev->amountCents, 'currency' => $ev->currency ?? $plan->currency, 'provider' => $provider,
            'provider_ref' => $ev->reference, 'status' => 'paid', 'created_at' => $at]);
        if (! $inserted) {
            return 'duplicate_payment';
        }
        $sub ??= new BillingSubscription(['user_id' => $ev->userId]);
        if ($sub->plan_id === 'lifetime') {
            return 'lifetime'; // free for life already: keep the payment on record, never replace the plan
        }
        $from = $sub->current_period_end && $sub->current_period_end->isFuture() && $sub->plan_id === $plan->id ? $sub->current_period_end : now();
        $end = $ev->periodEnd ?? $from->copy()->addDays($days);
        $sub->forceFill(['plan_id' => $plan->id, 'status' => 'active', 'provider' => $provider, 'provider_ref' => $ev->reference,
            'provider_customer_id' => $ev->customerId ?? $sub->provider_customer_id, 'current_period_end' => $end,
            'grace_until' => null, 'cancel_at_period_end' => false, 'canceled_at' => null,
            'last_event_at' => $sub->last_event_at && $sub->last_event_at->gt($at) ? $sub->last_event_at : $at])->save();
        DB::table('invoices')->where('provider', $provider)->where('provider_ref', $ev->reference)->update(['period_end' => $end]);
        AuditLog::record($provider, 'payment_received', 'user', $ev->userId, ['reference' => $ev->reference, 'plan' => $plan->id]);
        $this->changed($sub);
        $u = User::find($ev->userId);
        DB::afterCommit(fn () => Accounts::safely(fn () => $u->notify(new Connected('plan', $plan->name))));

        return 'processed';
    }

    /**
     * Daily, and only with billing on: paid plans past their end (and any grace) become 'expired'.
     * Trials, Lifetime and admin-granted plans are never touched here. Open trades are never touched.
     */
    public function sweep(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $providers = array_diff(array_keys((array) config('billing.providers')), ['null']);
        $due = BillingSubscription::whereIn('provider', $providers)->where('plan_id', '!=', 'lifetime')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('status', 'active')->whereNotNull('current_period_end')->where('current_period_end', '<', now()))
                ->orWhere(fn ($w) => $w->where('status', 'past_due')->where(fn ($g) => $g->whereNull('grace_until')->orWhere('grace_until', '<', now()))))
            ->get();
        foreach ($due as $sub) {
            $sub->forceFill(['status' => 'expired'])->save();
            AuditLog::record('laravel', 'subscription_expired', 'user', $sub->user_id, ['plan' => $sub->plan_id]);
            $this->changed($sub);
        }

        return $due->count();
    }

    private function changed(BillingSubscription $sub): void
    {
        DB::afterCommit(fn () => Accounts::safely(fn () => $this->bus->publish('billing.changed',
            ['user_id' => $sub->user_id, 'plan_id' => $sub->plan_id, 'status' => $sub->status])));
    }
}
