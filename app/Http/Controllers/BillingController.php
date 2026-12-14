<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use App\Pipstream\Pricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Plans (priced in USD) and Paystack checkout. Activation happens in the webhook. Without Paystack keys, paid plans take early access requests. */
class BillingController extends Controller
{
    public function show(Request $r)
    {
        $b = $r->user()->billing;

        return [
            'current' => $b ? ['plan' => $b->plan_id, 'plan_name' => $b->plan?->name, 'status' => $b->status,
                'entitled' => $b->isEntitled(), 'until' => $b->current_period_end] : null,
            'can_pay' => (bool) config('pipstream.paystack_secret'),
            // paid plans aren't open to new members yet: "Get early access" instead of a checkout
            'early_access' => ! config('pipstream.paystack_secret'),
            'request' => AccessRequestController::latest($r->user()->id),
        ] + Pricing::present($r, $r->user()->price_currency);
    }

    public function checkout(Request $r)
    {
        $plan = Plan::findOrFail($r->validate(['plan' => ['required', 'string']])['plan']);
        abort_if($plan->price_cents <= 0, 422, 'This plan is free.');
        abort_if(Accounts::isLifetime($r->user()), 422, 'You are a Lifetime member: every feature is already yours, free.');
        abort_unless(config('pipstream.paystack_secret'), 503, 'Payments are not set up yet.');
        $ref = Ids::new('pay');
        $res = Http::withToken(config('pipstream.paystack_secret'))->timeout(15)
            ->post('https://api.paystack.co/transaction/initialize', [
                'email' => $r->user()->email, 'amount' => $plan->price_cents, 'currency' => $plan->currency,
                'reference' => $ref, 'channels' => ['card', 'mobile_money'],
                'callback_url' => url('/app/billing?paid=1'),
                'metadata' => ['user_id' => $r->user()->id, 'plan_id' => $plan->id],
            ])->throw()->json();

        return ['url' => $res['data']['authorization_url'], 'reference' => $ref];
    }
}
