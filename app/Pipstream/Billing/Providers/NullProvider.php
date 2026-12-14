<?php

namespace App\Pipstream\Billing\Providers;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Pipstream\Billing\BillingEvent;
use App\Pipstream\Billing\BillingProvider;
use App\Pipstream\Billing\CheckoutSession;
use Illuminate\Http\Request;

/** No provider chosen yet: never configured, never verifies a webhook, never takes a payment. */
class NullProvider implements BillingProvider
{
    public function name(): string
    {
        return 'null';
    }

    public function configured(): bool
    {
        return false;
    }

    public function createCheckout(User $user, Plan $plan, string $returnUrl): CheckoutSession
    {
        throw new \LogicException('No payment provider is set up.');
    }

    public function subscriptionStatus(BillingSubscription $sub): ?string
    {
        return null;
    }

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(array $payload): BillingEvent
    {
        return new BillingEvent('none', 'none', BillingEvent::IGNORED);
    }
}
