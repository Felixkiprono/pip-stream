<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing scaffold (inactive while BILLING_ENABLED=false) and cookie consent records.
 *
 * - plans: edited from Admin → Plans & pricing instead of seeds. Adds what the pricing page and the
 *   entitlement service need (description, interval, channel limit, hosted MetaTrader, shown or hidden,
 *   order, the provider's own price ids for a future checkout).
 * - billing_subscriptions: one row per customer, reused. Adds provider customer id, cancel-at-period-end,
 *   cancellation time, a grace period for failed payments, the time of the last provider event applied
 *   (so an older event never overwrites a newer one) and a billing-review flag (refunds, chargebacks).
 *   New status 'expired'. The engine copies only for 'trialing' and 'active', so nothing else changes there.
 * - invoices: are the payments table. Adds plan, period and refund state.
 * - billing_events: every verified provider webhook, once (unique provider + event id), with its
 *   processing state so failed or held events can be retried (`php artisan pipstream:billing-retry`).
 * - cookie_consents: each cookie choice made in the banner (categories, policy version, time).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            $t->text('description')->nullable();
            $t->string('interval', 10)->default('month');       // month | year
            $t->integer('max_channels')->nullable();           // null: no limit
            $t->boolean('hosted_mt')->default(false);          // hosted MetaTrader (MetaApi) allowed
            $t->boolean('public')->default(true);              // shown on the pricing page
            $t->integer('sort_order')->default(0);
            $t->jsonb('provider_prices')->default('{}');       // {"paddle": "pri_…"}: set when a provider is chosen
            $t->timestampTz('updated_at')->nullable();
        });
        DB::table('plans')->whereIn('id', ['pro', 'lifetime'])->update(['hosted_mt' => true]);
        DB::table('plans')->where('id', 'lifetime')->update(['public' => false, 'sort_order' => 100]);
        DB::table('plans')->where('id', 'trial')->update(['sort_order' => 0]);
        DB::table('plans')->where('id', 'pro')->update(['sort_order' => 10]);

        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_status_check');
        DB::statement("alter table billing_subscriptions add constraint billing_subscriptions_status_check
            check (status in ('trialing','active','past_due','canceled','expired'))");
        Schema::table('billing_subscriptions', function (Blueprint $t) {
            $t->string('provider_customer_id')->nullable();
            $t->boolean('cancel_at_period_end')->default(false);
            $t->timestampTz('canceled_at')->nullable();
            $t->timestampTz('grace_until')->nullable();
            $t->timestampTz('last_event_at')->nullable();
            $t->string('review_reason', 40)->nullable();       // refund | chargeback: someone should look
        });

        Schema::table('invoices', function (Blueprint $t) {
            $t->string('plan_id', 40)->nullable();
            $t->timestampTz('period_end')->nullable();
            $t->string('refund_status', 20)->nullable();       // partial | full | chargeback
            $t->integer('refunded_cents')->default(0);
            $t->timestampTz('refunded_at')->nullable();
        });

        Schema::create('billing_events', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 20);
            $t->string('event_id', 190);
            $t->string('type', 80);                              // the provider's own name
            $t->string('kind', 40)->nullable();                  // normalised: payment_succeeded, payment_failed, …
            $t->string('user_id')->nullable()->index();
            $t->string('status', 15)->default('pending');        // pending | processed | ignored | failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->text('error')->nullable();
            $t->jsonb('payload');
            $t->timestampTz('occurred_at')->nullable();
            $t->timestampTz('received_at')->useCurrent();
            $t->timestampTz('processed_at')->nullable();
            $t->unique(['provider', 'event_id']);
            $t->index(['status', 'received_at']);
        });

        Schema::create('cookie_consents', function (Blueprint $t) {
            $t->id();
            $t->string('consent_id', 64)->index();               // random id kept in the browser with the choice
            $t->string('user_id')->nullable()->index();
            $t->string('action', 20);                            // accept_all | reject_optional | custom | withdraw
            $t->jsonb('categories');                             // {"necessary": true, "analytics": false, "marketing": false}
            $t->string('version', 20);
            $t->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cookie_consents');
        Schema::dropIfExists('billing_events');
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['plan_id', 'period_end', 'refund_status', 'refunded_cents', 'refunded_at']));
        Schema::table('billing_subscriptions', fn (Blueprint $t) => $t->dropColumn(['provider_customer_id', 'cancel_at_period_end', 'canceled_at', 'grace_until', 'last_event_at', 'review_reason']));
        DB::table('billing_subscriptions')->where('status', 'expired')->update(['status' => 'canceled']);
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_status_check');
        DB::statement("alter table billing_subscriptions add constraint billing_subscriptions_status_check
            check (status in ('trialing','active','past_due','canceled'))");
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn(['description', 'interval', 'max_channels', 'hosted_mt', 'public', 'sort_order', 'provider_prices', 'updated_at']));
    }
};
