<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.sessions_revoked_at: when every sign-in of the account was last ended ("It wasn't me",
 * "Sign out everywhere", a password change). A browser session that has no login_sessions row
 * (signed in before rows existed) is signed out if it shows up after this, so ending every
 * session really ends every session, wherever SESSION_DRIVER (Redis) keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestampTz('sessions_revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('sessions_revoked_at');
        });
    }
};
