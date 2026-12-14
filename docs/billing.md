# Billing, plans and entitlements

Status: **scaffold, switched off** (`BILLING_ENABLED=false`). PipStream runs as a trial. Nobody is asked for
payment details and no checkout button works. Paid plans show "Get early access".

## Plans and prices

Set in **Admin → Plans & pricing** (superadmin): name, US$ price, month or year, broker and channel limits,
live copying, hosted MetaTrader, shown or hidden on the pricing page, and the provider's own price id for a future
checkout. Every change is in the audit log (`plan_created`, `plan_updated`) with old and new values. Plans are
hidden, never deleted. `trial` and `lifetime` are always free.

## What a customer may use

`App\Pipstream\Billing\Entitlements` is the only place that decides. Controllers call `allows($user, 'live' | 'hosted_mt')`
and `limit($user, 'brokers' | 'channels')`.

| State | When | Access |
|---|---|---|
| `lifetime` | Lifetime plan | everything |
| `trial` | `trialing`, period not over | the trial plan |
| `active` | `active`, period not over | the plan |
| `canceling` | cancelled, paid through the period | the plan until the period ends |
| `grace` | `past_due`, inside `BILLING_GRACE_DAYS` | the plan |
| `expired` | anything else | the free plan's limits, no live, no hosted MetaTrader |

Losing access **never closes open trades or removes stop losses / take profits**. It only stops new things.
The engine copies only for `trialing` and `active` (unchanged); it does not look at dates, so a trial past its
end still copies until an admin revokes it (Admin → Customers → Trial access) or billing's sweep runs.

## Providers

`App\Pipstream\Billing\BillingProvider` (create checkout, subscription status, verify webhook, parse webhook).
`PaystackProvider` wraps the existing Paystack integration; `NullProvider` is "none". To add Paddle or Polar:
write a class implementing the interface, add it to `config/billing.php` `providers`, set `BILLING_PROVIDER`.
Core logic (`BillingService`) never reads provider payloads.

## Webhooks

`POST /webhooks/billing/{provider}` (and `/webhooks/paystack`, the address Paystack already has).

1. Signature checked by the provider class (401 and an audit row if wrong; 404 for an unknown or unconfigured provider).
2. Stored once in `billing_events` (unique provider + event id): a repeat answers `duplicate` and does nothing.
3. Billing off: stored as `pending` and applied later. Billing on: applied in a transaction.
4. An event older than the last one applied to that subscription never changes its status (out-of-order safe).
   Payments are idempotent on their reference in `invoices`.
5. A failure is stored as `failed` with the error; `php artisan pipstream:billing-retry` (every 15 minutes)
   retries up to `BILLING_WEBHOOK_MAX_ATTEMPTS`, applies held events, and expires lapsed paid plans.

Returning from checkout grants nothing; only a verified webhook does. Refunds and chargebacks mark the payment
and set `review_reason` on the subscription for a person to review; access is not revoked automatically.

## Turning billing on

Before switching on, settle the items in `docs/legal-open-items.md` (provider name, refund policy).

1. Choose the provider, add its keys, and point its webhook at `/webhooks/billing/{provider}`.
2. If it needs one, set each paid plan's provider price id in Admin → Plans & pricing.
3. Add the provider name and refund policy to the Terms (see `docs/legal-open-items.md`).
4. Set `BILLING_ENABLED=true`. Held webhooks are applied on the next `pipstream:billing-retry`.

## Trials

Admin → Customers → a customer → **Trial access**: grant (new trial), extend (more days), revoke (end now; a
reason is required). Logged as `trial_granted`, `trial_extended`, `trial_revoked`. Open trades are left alone.

## Cookie consent

`web/src/lib/consent.ts`. Only strictly necessary cookies and storage are used today. Optional scripts must be
loaded through `loadOptionalScript()` / `whenConsented()`, which do nothing until the visitor accepts that
category. Choices are recorded in `cookie_consents` (random id, categories, policy version, time). Landing-page
visit counting is first-party, server-side and runs for everyone (operational).
