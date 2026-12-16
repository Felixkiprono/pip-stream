<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.hide_noise: the customer chose to hide chat, promo and result posts (IgnoredPost::NOT_A_TRADE)
 * from their Parsing log and Activity. Missed signals (no SL, unclear) always stay visible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('hide_noise')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('hide_noise');
        });
    }
};
