<?php

namespace App\Pipstream\Billing\Providers;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Pipstream\Billing\BillingEvent;
use App\Pipstream\Billing\BillingProvider;
use App\Pipstream\Billing\CheckoutSession;
use App\Pipstream\Ids;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Paystack (card, plus local methods such as M-Pesa where Paystack offers them), the integration PipStream already had, moved behind BillingProvider.
 * One-off charges for one period; the webhook (HMAC-SHA512 of the raw body) is what grants access.
 * Paystack's events carry no event id, so event + data.id (or reference) is used as one.
 */
class PaystackProvider implements BillingProvider
{
    public function name(): string
    {
        return 'paystack';
    }

    private function secret(): ?string
    {
        return config('pipstream.paystack_secret') ?: null;
    }

    public function configured(): bool
    {
        return (bool) $this->secret();
    }

    public function createCheckout(User $user, Plan $plan, string $returnUrl): CheckoutSession
    {
        $ref = Ids::new('pay');
        $res = Http::withToken($this->secret())->timeout(15)
            ->post('https://api.paystack.co/transaction/initialize', [
                'email' => $user->email, 'amount' => $plan->price_cents, 'currency' => $plan->currency,
                'reference' => $ref, 'channels' => ['card', 'mobile_money'],
                'callback_url' => $returnUrl,
                'metadata' => ['user_id' => $user->id, 'plan_id' => $plan->id],
            ])->throw()->json();

        return new CheckoutSession($res['data']['authorization_url'], $ref);
    }

    public function subscriptionStatus(BillingSubscription $sub): ?string
    {
        return null; // one-off charges: there is no subscription at Paystack to ask about
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = $this->secret();
        $sig = (string) $request->header('x-paystack-signature');

        return $secret && $sig !== '' && hash_equals(hash_hmac('sha512', $request->getContent(), $secret), $sig);
    }

    public function parseWebhook(array $payload): BillingEvent
    {
        $type = (string) ($payload['event'] ?? 'unknown');
        $d = $payload['data'] ?? [];
        $meta = $d['metadata'] ?? $d['subscription']['metadata'] ?? $d['transaction']['metadata'] ?? [];
        $id = $type.':'.($d['id'] ?? $d['reference'] ?? $d['transaction']['reference'] ?? md5(json_encode($payload)));
        $at = $d['paid_at'] ?? $d['updated_at'] ?? $d['createdAt'] ?? $d['created_at'] ?? null;
        $kind = match ($type) {
            'charge.success' => BillingEvent::PAYMENT_SUCCEEDED,
            'charge.failed', 'invoice.payment_failed' => BillingEvent::PAYMENT_FAILED,
            'subscription.disable', 'subscription.not_renew' => BillingEvent::SUBSCRIPTION_CANCELED,
            'refund.processed' => BillingEvent::REFUNDED,
            'charge.dispute.create' => BillingEvent::CHARGEBACK,
            default => BillingEvent::IGNORED,
        };

        return new BillingEvent(
            id: $id, type: $type, kind: $kind,
            userId: isset($meta['user_id']) ? (string) $meta['user_id'] : null,
            planId: isset($meta['plan_id']) ? (string) $meta['plan_id'] : null,
            reference: $d['reference'] ?? $d['transaction_reference'] ?? $d['transaction']['reference'] ?? null,
            amountCents: isset($d['amount']) ? (int) $d['amount'] : null,
            currency: $d['currency'] ?? null,
            occurredAt: $at ? CarbonImmutable::parse($at) : null,
            customerId: isset($d['customer']['customer_code']) ? (string) $d['customer']['customer_code'] : null,
            reason: $d['gateway_response'] ?? $d['reason'] ?? null,
        );
    }
}
