<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prices are in US dollars (Pro: KES 2,500 became US$19). A customer may choose to see an
 * estimate in another currency (users.price_currency, null = USD); billing stays in USD.
 *
 * access_requests: "Get early access" for a paid plan while paid plans aren't open to new
 * members. A row is a request (plan, email) and nothing else: no card, no charge, no reserved
 * price. Anyone may ask from the landing page (email only) or signed in.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')->where('id', 'pro')->where('currency', 'KES')->update(['price_cents' => 1900, 'currency' => 'USD']);
        DB::table('plans')->whereIn('id', ['trial', 'lifetime'])->update(['currency' => 'USD']);

        Schema::table('users', function (Blueprint $t) {
            $t->string('price_currency', 3)->nullable();
        });

        Schema::create('access_requests', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('plan_id', 40);
            $t->string('user_id')->nullable()->index();  // null: asked from the landing page, signed out
            $t->string('email', 190)->index();
            $t->text('note')->nullable();
            $t->string('country', 2)->nullable();        // from the IP, for planning only
            $t->string('currency', 3)->nullable();       // the currency they were looking at
            $t->integer('price_cents');                  // the USD list price shown when they asked
            $t->string('ip', 45)->nullable();
            $t->string('status', 15)->default('pending'); // pending | contacted | invited | declined | withdrawn
            $t->text('admin_note')->nullable();
            $t->string('handled_by')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_requests');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('price_currency'));
        DB::table('plans')->where('id', 'pro')->where('currency', 'USD')->update(['price_cents' => 250000, 'currency' => 'KES']);
        DB::table('plans')->whereIn('id', ['trial', 'lifetime'])->update(['currency' => 'KES']);
    }
};
