<?php

namespace App\Pipstream\Billing;

use Carbon\CarbonImmutable;

/** A provider webhook in our own words. `kind` is one of the KIND_* constants. */
final class BillingEvent
{
    public const PAYMENT_SUCCEEDED = 'payment_succeeded';   // first payment or a renewal

    public const PAYMENT_FAILED = 'payment_failed';

    public const SUBSCRIPTION_CANCELED = 'subscription_canceled';

    public const REFUNDED = 'refunded';

    public const CHARGEBACK = 'chargeback';

    public const IGNORED = 'ignored';                       // a provider event we don't act on

    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $kind,
        public readonly ?string $userId = null,
        public readonly ?string $planId = null,
        public readonly ?string $reference = null,
        public readonly ?int $amountCents = null,
        public readonly ?string $currency = null,
        public readonly ?CarbonImmutable $occurredAt = null,
        public readonly ?CarbonImmutable $periodEnd = null,
        public readonly ?string $customerId = null,
        public readonly ?string $reason = null,
    ) {}
}
