<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Pipstream\Billing\BillingService;
use App\Pipstream\Billing\Entitlements;
use App\Pipstream\Pricing;
use Illuminate\Http\Request;

/**
 * Plans (priced in USD, set in Admin → Plans & pricing) and checkout. While BILLING_ENABLED=false,
 * paid plans take "Get early access" requests and no payment details are asked for. With billing on,
 * access is granted by the provider's verified webhook (BillingService), never by returning here.
 */
class BillingController extends Controller
{
    public function show(Request $r, BillingService $billing, Entitlements $ent)
    {
        $b = $r->user()->billing;
        $e = $ent->for($r->user());
        $canPay = $billing->checkoutAvailable();

        return [
            'current' => $b ? ['plan' => $b->plan_id, 'plan_name' => $b->plan?->name, 'status' => $b->status, 'state' => $e['state'],
                'entitled' => $e['entitled'], 'until' => $b->current_period_end, 'grace_until' => $e['grace_until'],
                'cancel_at_period_end' => (bool) $b->cancel_at_period_end] : null,
            'limits' => $e['limits'],
            'billing_enabled' => $billing->enabled(),
            'can_pay' => $canPay,
            // paid plans aren't open to new members yet: "Get early access" instead of a checkout
            'early_access' => ! $canPay,
            'request' => AccessRequestController::latest($r->user()->id),
        ] + Pricing::present($r, $r->user()->price_currency);
    }

    public function checkout(Request $r, BillingService $billing)
    {
        $plan = Plan::findOrFail($r->validate(['plan' => ['required', 'string']])['plan']);
        $s = $billing->checkout($r->user(), $plan);

        return ['url' => $s->url, 'reference' => $s->reference];
    }
}
