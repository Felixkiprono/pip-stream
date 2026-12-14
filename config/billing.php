<?php

use App\Pipstream\Billing\Providers\NullProvider;
use App\Pipstream\Billing\Providers\PaystackProvider;

/*
 * Billing. Off during the trial: nobody is asked for payment details and no checkout button works.
 * Plans and prices are edited in Admin → Plans & pricing whether billing is on or off.
 *
 * Turning it on later: choose a provider (BILLING_PROVIDER), give it its keys, set the plan's provider
 * price id in Admin if the provider needs one, point the provider's webhook at
 * https://pips.stream/webhooks/billing/{provider}, then set BILLING_ENABLED=true. Webhooks that
 * arrived while billing was off are kept and applied by `php artisan pipstream:billing-retry`.
 * Access is only ever granted from a verified webhook, never from the customer returning from checkout.
 */
return [
    'enabled' => (bool) env('BILLING_ENABLED', false),

    // paystack (the integration that exists today) | null (no provider). Paddle or Polar: add a class in
    // app/Pipstream/Billing/Providers implementing BillingProvider and list it here.
    'provider' => env('BILLING_PROVIDER', 'paystack'),
    'providers' => [
        'paystack' => PaystackProvider::class,
        'null' => NullProvider::class,
    ],

    // A failed renewal keeps paid features this many days before they stop (past_due → expired).
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 3),

    // How often a webhook that failed to apply is retried before it waits for a person.
    'max_attempts' => (int) env('BILLING_WEBHOOK_MAX_ATTEMPTS', 5),

    // Length of a paid period when the provider doesn't say (Paystack one-off charges).
    'period_days' => ['month' => 30, 'year' => 365],
];
