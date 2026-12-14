<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admin audit log, version 2: who (actor type and role at the time), from where (IP, coarse
 * device), which customer was affected, the outcome, a reason, and the request id that ties it
 * to application logs. Plus tamper evidence: every row stores sha256(previous row's hash + this
 * row) in insertion order (`seq`), computed by the database itself, so editing or deleting a
 * row breaks the chain (`php artisan pipstream:audit-verify`).
 *
 * The table stays append-only (UPDATE/DELETE raise). The one exception is retention pruning,
 * which must set `pipstream.audit_prune = on` in its own transaction
 * (`php artisan pipstream:prune-security`); pruning removes the oldest rows only, so the chain
 * still verifies from the first remaining row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
alter table audit_log
  add column uid             uuid not null default gen_random_uuid(),
  add column seq             bigint,
  add column actor_type      text not null default 'system',
  add column actor_role      text,
  add column outcome         text not null default 'success',
  add column subject_user_id text,
  add column reason          text,
  add column ip              text,
  add column user_agent      text,
  add column request_id      text,
  add column prev_hash       text,
  add column hash            text;

create or replace function audit_log_digest(prev text, r audit_log) returns text language sql immutable as $$
  select encode(sha256(convert_to(concat_ws('|', coalesce(prev, ''), r.seq::text, r.uid::text,
    to_char(r.at at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US'), r.actor, r.actor_type, coalesce(r.actor_role, ''),
    r.action, coalesce(r.entity, ''), coalesce(r.entity_id, ''), r.outcome, coalesce(r.subject_user_id, ''),
    coalesce(r.reason, ''), coalesce(r.ip, ''), coalesce(r.request_id, ''), r.detail::text), 'UTF8')), 'hex')
$$;

-- backfill: existing rows in id order become the start of the chain
alter table audit_log disable trigger audit_log_no_update;
do $$
declare r audit_log; prev text := null; n bigint := 0;
begin
  for r in select * from audit_log order by id loop
    n := n + 1;
    r.seq := n;
    r.actor_type := case when r.actor like 'usr\_%' then 'user' when r.actor in ('paystack','telegram') then 'service' else 'system' end;
    r.subject_user_id := case when r.entity = 'user' then r.entity_id when r.actor like 'usr\_%' then r.actor end;
    update audit_log set seq = n, actor_type = r.actor_type, subject_user_id = r.subject_user_id, prev_hash = prev,
      hash = audit_log_digest(prev, r) where id = r.id;
    prev := audit_log_digest(prev, r);
  end loop;
end $$;
alter table audit_log enable trigger audit_log_no_update;

create unique index if not exists audit_log_seq on audit_log(seq);
create unique index if not exists audit_log_uid on audit_log(uid);
create index if not exists audit_log_at on audit_log(at);
create index if not exists audit_log_actor on audit_log(actor, at);
create index if not exists audit_log_subject on audit_log(subject_user_id, at);
create index if not exists audit_log_entity on audit_log(entity, entity_id);
create index if not exists audit_log_request on audit_log(request_id);

create or replace function audit_log_chain() returns trigger language plpgsql as $$
declare last audit_log;
begin
  perform pg_advisory_xact_lock(hashtext('pipstream:audit_log'));
  select * into last from audit_log order by seq desc nulls last limit 1;
  new.seq := coalesce(last.seq, 0) + 1;
  new.at := coalesce(new.at, now());
  new.prev_hash := last.hash;
  new.hash := audit_log_digest(last.hash, new);
  return new;
end $$;
create trigger audit_log_chain before insert on audit_log for each row execute function audit_log_chain();

create or replace function audit_log_immutable() returns trigger language plpgsql as $$
begin
  if tg_op = 'DELETE' and current_setting('pipstream.audit_prune', true) = 'on' then
    return old;
  end if;
  raise exception 'audit_log is append-only';
end $$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
drop trigger if exists audit_log_chain on audit_log;
drop index if exists audit_log_at; drop index if exists audit_log_actor; drop index if exists audit_log_entity;
drop function if exists audit_log_chain();
create or replace function audit_log_immutable() returns trigger language plpgsql as $$
begin raise exception 'audit_log is append-only'; end $$;
drop function if exists audit_log_digest(text, audit_log);
alter table audit_log drop column uid, drop column seq, drop column actor_type, drop column actor_role, drop column outcome,
  drop column subject_user_id, drop column reason, drop column ip, drop column user_agent, drop column request_id,
  drop column prev_hash, drop column hash;
SQL);
    }
};
