<?php

namespace App\Pipstream\Billing;

final class CheckoutSession
{
    public function __construct(public readonly string $url, public readonly string $reference) {}
}
