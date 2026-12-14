<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * hosting_requests: the waitlist for hosted MetaTrader (MT4/MT5 terminals we would run for a
 * customer). Nothing is hosted yet: a row is a request plus the hosting terms the customer
 * accepted (version, time, IP). No MetaTrader login or password is collected here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_requests', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('user_id')->index();
            $t->string('platform', 10)->nullable();      // mt4 | mt5 | either
            $t->string('broker', 80)->nullable();        // the broker name they mean to use, free text
            $t->text('note')->nullable();                // anything the customer wants to tell us
            $t->string('terms_version', 20);
            $t->timestampTz('terms_accepted_at');
            $t->string('terms_ip', 45)->nullable();
            $t->string('status', 15)->default('pending'); // pending | waitlist | contacted | invited | declined | withdrawn
            $t->text('admin_note')->nullable();          // internal, the customer never sees it
            $t->string('handled_by')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_requests');
    }
};
