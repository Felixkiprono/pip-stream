<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email links: "confirm your email" after sign-up, and "confirm your new email" when a customer
 * changes it. Only a SHA-256 of the link's token is stored; a link works once and expires.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_verifications', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_id')->index();
            $t->string('purpose', 16); // verify | change
            $t->string('email', 190);
            $t->string('token_hash', 64)->unique();
            $t->timestampTz('expires_at');
            $t->timestampTz('consumed_at')->nullable();
            $t->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verifications');
    }
};
