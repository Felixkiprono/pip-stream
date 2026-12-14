<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - legal_acceptances: each document version a customer agreed to (Terms, Privacy, Risk,
 *   Founding Member terms), when, from which IP. Replaces the single users.terms_* columns as the
 *   record (those stay for older code paths); existing acceptances are copied over.
 * - feedback: what customers send from "Send feedback", and the team's triage of it.
 * - copy_rule_versions: a snapshot of a copy rule every time it changes, written by a database
 *   trigger (so the app, the bot and the engine's seed all count). Automation history shows the
 *   settings that applied when a signal was handled, not today's settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_acceptances', function (Blueprint $t) {
            $t->id();
            $t->string('user_id')->index();
            $t->string('document', 20);            // terms | privacy | risk | founding
            $t->string('version', 20);
            $t->string('ip', 45)->nullable();
            $t->string('via', 20)->default('signup'); // signup | update
            $t->timestampTz('accepted_at')->useCurrent();
            $t->unique(['user_id', 'document', 'version']);
        });
        DB::statement("insert into legal_acceptances (user_id, document, version, ip, via, accepted_at)
            select u.id, d.doc, u.terms_version, u.terms_accepted_ip, 'signup', u.terms_accepted_at
            from users u cross join (values ('terms'), ('privacy'), ('risk')) d(doc)
            where u.terms_version is not null and u.terms_accepted_at is not null");

        Schema::create('feedback', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('user_id')->index();
            $t->string('category', 20);            // onboarding | signals | execution | broker | usability | billing | other
            $t->string('kind', 10)->default('idea'); // idea | problem | praise
            $t->text('message');
            $t->jsonb('diagnostics')->nullable();  // only when the customer ticks "include details"
            $t->string('page', 200)->nullable();
            $t->string('status', 15)->default('new'); // new | triaged | in_progress | resolved | closed
            $t->string('priority', 5)->nullable();  // p0..p3
            $t->text('admin_note')->nullable();     // internal
            $t->text('reply')->nullable();          // shown to the customer
            $t->string('handled_by')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
            $t->timestampTz('resolved_at')->nullable();
            $t->timestampTz('notified_at')->nullable();
            $t->index(['status', 'created_at']);
        });

        Schema::create('copy_rule_versions', function (Blueprint $t) {
            $t->id();
            $t->string('copy_rule_id')->index();
            $t->string('user_id')->index();
            $t->jsonb('settings');
            $t->timestampTz('valid_from', 6)->useCurrent();
            $t->index(['copy_rule_id', 'valid_from']);
        });
        DB::unprepared(<<<'SQL'
create or replace function copy_rule_snapshot() returns trigger language plpgsql as $$
declare s jsonb := to_jsonb(new) - 'created_at' - 'updated_at';
begin
  if tg_op = 'UPDATE' and s = (to_jsonb(old) - 'created_at' - 'updated_at') then
    return new;
  end if;
  insert into copy_rule_versions (copy_rule_id, user_id, settings, valid_from) values (new.id, new.user_id, s, clock_timestamp());
  return new;
end $$;
create trigger copy_rule_snapshot after insert or update on copy_rules for each row execute function copy_rule_snapshot();
insert into copy_rule_versions (copy_rule_id, user_id, settings, valid_from)
  select id, user_id, to_jsonb(c) - 'created_at' - 'updated_at', updated_at from copy_rules c;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists copy_rule_snapshot on copy_rules; drop function if exists copy_rule_snapshot();');
        Schema::dropIfExists('copy_rule_versions');
        Schema::dropIfExists('feedback');
        Schema::dropIfExists('legal_acceptances');
    }
};
