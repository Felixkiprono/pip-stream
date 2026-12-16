<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff security: authenticator-app two-step sign-in (TOTP) and small staff roles.
 *
 * - users.totp_secret: the base32 secret, encrypted with APP_KEY (Laravel `encrypted` cast). Null: not set up.
 * - users.totp_confirmed_at: when the authenticator was confirmed with a first code.
 * - users.totp_recovery_codes: encrypted JSON list of HMACs of the unused recovery codes (never the codes).
 * - users.totp_last_step: the last 30-second step accepted, so a code can't be replayed.
 * - users.invited_by / invited_at: who added this staff member from Admin → Team.
 *
 * Roles (users.role): customer | viewer | support | admin | superadmin. Staff (viewer and up)
 * must use an authenticator app before the admin console opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('totp_secret')->nullable();
            $t->timestampTz('totp_confirmed_at')->nullable();
            $t->text('totp_recovery_codes')->nullable();
            $t->bigInteger('totp_last_step')->nullable();
            $t->string('invited_by')->nullable();
            $t->timestampTz('invited_at')->nullable();
        });
        DB::statement('alter table users drop constraint if exists users_role_check');
        DB::statement("alter table users add constraint users_role_check check (role in ('superadmin','admin','support','viewer','customer'))");
    }

    public function down(): void
    {
        DB::table('users')->whereIn('role', ['support', 'viewer'])->update(['role' => 'customer']);
        DB::statement('alter table users drop constraint if exists users_role_check');
        DB::statement("alter table users add constraint users_role_check check (role in ('superadmin','admin','customer'))");
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['totp_secret', 'totp_confirmed_at', 'totp_recovery_codes', 'totp_last_step', 'invited_by', 'invited_at']);
        });
    }
};
