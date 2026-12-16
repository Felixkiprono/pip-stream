<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.last_seen_at (set by the 'active' middleware at most every 5 minutes) for the
 * superadmin's active-user numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestampTz('last_seen_at')->nullable()->index();
        });
        // seeding the superadmin moved to AppServiceProvider (after every `migrate`): run from here it used
        // today's models before later migrations had added their columns, so a fresh `migrate` failed
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('last_seen_at'));
    }
};
