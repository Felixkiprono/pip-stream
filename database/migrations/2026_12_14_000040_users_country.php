<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.country: the country a customer picks in Settings (ISO 3166-1 alpha-2), or null.
 * It decides which local touches they see (payment methods, phone prefix, local-currency
 * estimate). With none, the country of the request's IP is used; with neither, everything is
 * global (US dollars, card).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('country');
        });
    }
};
