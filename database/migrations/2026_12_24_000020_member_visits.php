<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * member_visits: one row per visit a customer makes to the app (App\Pipstream\Visits), for the
 * superadmin's member activity report. users.last_seen_at only keeps the latest moment.
 *
 * Visits from before this table are pieced together from sign-ins and logged actions, so the report
 * is useful from day one; those rows are marked `estimated` (real visits were probably longer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_visits', function (Blueprint $t) {
            $t->id();
            $t->string('user_id');
            $t->timestampTz('started_at');
            $t->timestampTz('last_at')->index();
            $t->boolean('estimated')->default(false);
            $t->index(['user_id', 'last_at']);
        });
        DB::statement(<<<'SQL'
            insert into member_visits (user_id, started_at, last_at, estimated)
            with pts as (
              select user_id, created_at as at from login_sessions
              union select user_id, last_seen_at from login_sessions
              union select user_id, created_at from login_attempts where outcome = 'success'
              union select actor, at from audit_log where actor_type = 'customer' and coalesce(detail->>'via', '') <> 'bot'
              union select id, last_seen_at from users where last_seen_at is not null
            ), marks as (
              select p.user_id, p.at, case when p.at - lag(p.at) over w <= interval '30 minutes' then 0 else 1 end as first
              from pts p join users u on u.id = p.user_id and u.role = 'customer'
              where p.at >= now() - interval '180 days'
              window w as (partition by p.user_id order by p.at)
            ), visits as (
              select user_id, at, sum(first) over (partition by user_id order by at) as n from marks
            )
            select user_id, min(at), max(at), true from visits group by user_id, n
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('member_visits');
    }
};
