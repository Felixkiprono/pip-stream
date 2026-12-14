<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two paid plans, Pro (US$25/month) and Max (US$36/month), both "Get early access" while billing is off.
 * The free trial is no longer offered on the pricing page; existing trials, the Practice account and the
 * Sandbox keep working, and new sign-ups still practise on simulated money.
 *
 * Limits per plan (all editable in Admin → Plans & pricing): Telegram channels, demo and live broker
 * accounts (max_accounts = demo + live, the total that can be connected), executed orders a month
 * (shown and counted; not yet enforced by the engine), and the plan's feature list for the pricing page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            $t->integer('max_demo_accounts')->nullable();
            $t->integer('max_live_accounts')->nullable();
            $t->integer('max_orders_month')->nullable();
            $t->jsonb('features')->default('[]');
        });

        $plan = fn (array $p) => DB::table('plans')->upsert([$p + ['currency' => 'USD', 'interval' => 'month', 'updated_at' => now()]], ['id']);
        $plan(['id' => 'pro', 'name' => 'Pro', 'price_cents' => 2500, 'description' => 'For following a handful of channels on real accounts.',
            'max_channels' => 8, 'max_demo_accounts' => 2, 'max_live_accounts' => 2, 'max_accounts' => 4, 'max_orders_month' => 2000,
            'allow_live' => true, 'hosted_mt' => true, 'public' => true, 'sort_order' => 10, 'provider_prices' => '{}',
            'features' => json_encode([
                'Risk controls: fixed lots or % risk, daily loss and open-trade limits',
                'Trade management from channel updates: several take profits, break-even, partial closes',
                'Settings per channel',
                'Full execution history, with export',
            ])]);
        $plan(['id' => 'max', 'name' => 'Max', 'price_cents' => 3600, 'description' => 'For more channels and more live accounts.',
            'max_channels' => 20, 'max_demo_accounts' => 3, 'max_live_accounts' => 5, 'max_accounts' => 8, 'max_orders_month' => 5000,
            'allow_live' => true, 'hosted_mt' => true, 'public' => true, 'sort_order' => 20, 'provider_prices' => '{}',
            'features' => json_encode([
                'Everything in Pro, with higher limits',
                'Execution analytics across all your channels',
                'Priority support',
            ])]);
        // no longer sold; existing trials and new sign-ups' practice access keep using it
        DB::table('plans')->where('id', 'trial')->update(['public' => false, 'max_demo_accounts' => 1, 'max_live_accounts' => 0, 'updated_at' => now()]);
        // founding / lifetime: Max's account limits, no channel or order cap
        DB::table('plans')->where('id', 'lifetime')->update(['max_demo_accounts' => 3, 'max_live_accounts' => 5, 'max_accounts' => 8,
            'max_channels' => null, 'max_orders_month' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('plans')->where('id', 'max')->whereNotExists(fn ($q) => $q->from('billing_subscriptions')->whereColumn('plan_id', 'plans.id'))->delete();
        DB::table('plans')->where('id', 'trial')->update(['public' => true]);
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn(['max_demo_accounts', 'max_live_accounts', 'max_orders_month', 'features']));
    }
};
