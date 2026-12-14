<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account security: email two-step sign-in, sign-in history and revocable sessions.
 *
 * - users.two_factor_email_at: when the customer turned on email codes (null: off).
 * - two_factor_codes: one row per emailed code. Only an HMAC of the code is stored, never the code.
 * - login_sessions: one row per signed-in browser. The session itself lives in Redis (or wherever
 *   SESSION_DRIVER points); this row is what lets a customer or PipStream end it from elsewhere.
 * - login_attempts: every sign-in attempt on an existing account (success, wrong password, code
 *   asked, code wrong, blocked). Approximate location from the IP only, never GPS.
 *
 * Kept for PS_LOGIN_HISTORY_DAYS (default 180) by `php artisan pipstream:prune-security`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestampTz('two_factor_email_at')->nullable();
        });

        Schema::create('two_factor_codes', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('user_id')->index();
            $t->string('purpose', 20);                 // login | enable | disable
            $t->string('code_hash', 64);
            $t->smallInteger('attempts')->default(0);
            $t->string('ip', 45)->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('consumed_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['user_id', 'purpose', 'created_at']);
        });

        Schema::create('login_sessions', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('user_id')->index();
            $t->string('session_key', 64)->unique();   // random value kept inside the session, not the session id
            $t->string('ip', 45)->nullable();
            $t->string('country', 2)->nullable();
            $t->string('region', 100)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('device', 20)->nullable();      // desktop | mobile | tablet
            $t->string('browser', 40)->nullable();
            $t->string('os', 40)->nullable();
            $t->string('how', 20)->default('password'); // password | two_factor | reset | remembered | existing
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('last_seen_at')->useCurrent();
            $t->timestampTz('ended_at')->nullable();
            $t->string('end_reason', 30)->nullable();   // logout | revoked | revoked_all | password_changed | password_reset | suspended | expired
        });

        Schema::create('login_attempts', function (Blueprint $t) {
            $t->id();
            $t->string('user_id')->index();
            $t->string('outcome', 20);                 // success | failed | challenged | code_failed | blocked
            $t->string('ip', 45)->nullable();
            $t->string('country', 2)->nullable();
            $t->string('region', 100)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('device', 20)->nullable();
            $t->string('browser', 40)->nullable();
            $t->string('os', 40)->nullable();
            $t->string('login_session_id', 40)->nullable();
            $t->timestampTz('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_attempts');
        Schema::dropIfExists('login_sessions');
        Schema::dropIfExists('two_factor_codes');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('two_factor_email_at'));
    }
};
