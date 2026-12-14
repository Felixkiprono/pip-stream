<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in with Google. social_accounts ties an account to Google's own id for the person
 * ("sub"), never to an email address alone. users.has_password is false for accounts made with
 * Google until their owner sets a password (forgot password works for that).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_accounts', function (Blueprint $t) {
            $t->id();
            $t->text('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('provider', 20);
            $t->string('provider_id', 100);
            $t->string('email', 255)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('last_used_at')->nullable();
            $t->unique(['provider', 'provider_id']);
            $t->unique(['user_id', 'provider']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('has_password')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_accounts');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('has_password'));
    }
};
