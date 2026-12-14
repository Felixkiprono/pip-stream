<?php

namespace App\Pipstream\Billing;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * One payment provider (Paystack today; Paddle or Polar later). Everything provider-specific lives
 * behind this interface. Core subscription logic (BillingService) and access (Entitlements) never
 * look at a provider's own payloads.
 */
interface BillingProvider
{
    /** Short name used in URLs, billing_events.provider and billing_subscriptions.provider. */
    public function name(): string;

    /** Keys are present, so it can take payments and verify webhooks. */
    public function configured(): bool;

    /** Start a hosted checkout. Returning from it grants nothing: only a verified webhook does. */
    public function createCheckout(User $user, Plan $plan, string $returnUrl): CheckoutSession;

    /** The provider's view of a subscription, normalised to our statuses, or null if it can't say. */
    public function subscriptionStatus(BillingSubscription $sub): ?string;

    /** True only when the request carries a valid signature for this provider. */
    public function verifyWebhook(Request $request): bool;

    /** Turn a verified webhook body into one normalised event. */
    public function parseWebhook(array $payload): BillingEvent;
}
