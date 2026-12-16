<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * inbox_campaigns: one row per message the superadmin wrote in Admin → Inbox (to one customer, a
 * group, or everyone). Each customer's copy is a row in `notifications` (kind "message"), so it
 * shows in the app's Inbox with the alerts, and read counts come from there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('admin_id');
            $t->string('audience', 20);              // one | all | founding | trial | paid | ended | inactive
            $t->string('user_id')->nullable();       // set when audience = one
            $t->string('title', 120);
            $t->text('body');
            $t->string('link_url', 500)->nullable();
            $t->string('link_label', 40)->nullable();
            $t->boolean('telegram')->default(false); // also sent through @pip_stream_bot where connected
            $t->integer('total')->default(0);
            $t->integer('delivered')->default(0);
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_campaigns');
    }
};
