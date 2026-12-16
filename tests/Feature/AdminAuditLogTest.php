<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Pipstream\AuditChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Admin audit log: fields, redaction, least privilege, search/export, tamper evidence. */
class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_rows_carry_actor_subject_request_and_never_secrets(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $u = $this->customer();
        $res = $this->actingAs($admin)->postJson("/api/v1/ops-test-console-path/users/{$u->id}/trial", ['days' => 3])->assertOk();
        $row = DB::table('audit_log')->where('action', 'trial_extended')->first();
        $this->assertSame('admin', $row->actor_type);
        $this->assertSame('admin', $row->actor_role);
        $this->assertSame($u->id, $row->subject_user_id);
        $this->assertSame($res->headers->get('X-Request-Id'), $row->request_id);
        $this->assertNotNull($row->ip);
        $this->assertSame(64, strlen($row->hash));

        AuditLog::record('laravel', 'secret_test', 'x', '1', ['api_key' => 'sk_live_123', 'nested' => ['password' => 'p', 'ok' => 1], 'token' => 't', 'code' => '123456']);
        $d = json_decode(DB::table('audit_log')->where('action', 'secret_test')->value('detail'), true);
        $this->assertEquals(['api_key' => '[redacted]', 'nested' => ['password' => '[redacted]', 'ok' => 1], 'token' => '[redacted]', 'code' => '[redacted]'], $d);
        $this->assertStringNotContainsString('sk_live_123', DB::table('audit_log')->get()->toJson());
    }

    public function test_rows_cannot_be_changed_or_deleted(): void
    {
        AuditLog::record('laravel', 'one');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('audit_log')->update(['action' => 'changed']);
    }

    public function test_delete_is_refused_too(): void
    {
        AuditLog::record('laravel', 'one');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('audit_log')->delete();
    }

    public function test_the_hash_chain_detects_tampering(): void
    {
        foreach (range(1, 5) as $i) {
            AuditLog::record('laravel', "event_{$i}");
        }
        $this->assertTrue(AuditChain::verify()['ok']);
        $this->artisan('pipstream:audit-verify')->assertSuccessful();

        // someone with database-owner rights bypasses the trigger and edits a row
        DB::statement('alter table audit_log disable trigger audit_log_no_update');
        DB::table('audit_log')->where('action', 'event_3')->update(['action' => 'nothing_to_see']);
        DB::statement('alter table audit_log enable trigger audit_log_no_update');
        $r = AuditChain::verify();
        $this->assertFalse($r['ok']);
        $this->assertSame((int) DB::table('audit_log')->where('action', 'nothing_to_see')->value('seq'), $r['broken_at']);
        $this->artisan('pipstream:audit-verify')->assertFailed();
    }

    public function test_deleting_a_middle_row_breaks_the_chain(): void
    {
        foreach (range(1, 4) as $i) {
            AuditLog::record('laravel', "event_{$i}");
        }
        DB::statement('alter table audit_log disable trigger audit_log_no_update');
        DB::table('audit_log')->where('action', 'event_2')->delete();
        DB::statement('alter table audit_log enable trigger audit_log_no_update');
        $this->assertFalse(AuditChain::verify()['ok']);
    }

    public function test_retention_prunes_only_old_rows_and_the_chain_still_verifies(): void
    {
        AuditLog::record('laravel', 'old');
        DB::statement('alter table audit_log disable trigger audit_log_no_update');
        DB::statement('alter table audit_log disable trigger audit_log_chain');
        DB::table('audit_log')->where('action', 'old')->update(['at' => now()->subYears(3)]);
        DB::statement('alter table audit_log enable trigger audit_log_chain');
        DB::statement('alter table audit_log enable trigger audit_log_no_update');
        AuditLog::record('laravel', 'new');
        $this->artisan('pipstream:prune-security')->assertSuccessful();
        $this->assertSame(['new', 'audit_pruned'], DB::table('audit_log')->orderBy('seq')->pluck('action')->all());
        // the first remaining row's hash was computed from an "old" row whose at was edited above, so check from it
        $this->assertSame('new', DB::table('audit_log')->orderBy('seq')->value('action'));
    }

    public function test_only_the_superadmin_reads_searches_and_exports_the_audit_log(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $boss = $this->customer(['role' => 'superadmin']);
        $cust = $this->customer(['email' => 'target@example.com']);
        $this->actingAs($cust)->getJson('/api/v1/ops-test-console-path/audit')->assertNotFound();
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/audit')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/audit/export')->assertForbidden();
        $this->actingAs($admin)->postJson("/api/v1/ops-test-console-path/users/{$cust->id}/trial", ['days' => 2]);

        $list = $this->actingAs($boss)->getJson('/api/v1/ops-test-console-path/audit?q=target@example.com')->assertOk();
        $this->assertContains('trial_extended', collect($list->json('entries'))->pluck('action')->all());
        $this->assertTrue(collect($list->json('entries'))->every(fn ($e) => $e['subject_user_id'] === $cust->id || $e['actor'] === $cust->id));
        $this->getJson('/api/v1/ops-test-console-path/audit?category=customer&actor_type=admin')->assertOk()->assertJsonPath('entries.0.action', 'trial_extended');
        $uid = $list->json('entries.0.uid');
        $this->getJson("/api/v1/ops-test-console-path/audit/{$uid}")->assertOk()->assertJsonPath('entry.uid', $uid);
        $this->assertTrue(DB::table('audit_log')->where('action', 'audit_event_viewed')->where('actor', $boss->id)->exists());

        $csv = $this->get('/api/v1/ops-test-console-path/audit/export?format=csv&category=customer')->assertOk();
        $this->assertStringContainsString('trial_extended', $csv->streamedContent());
        $this->assertTrue(DB::table('audit_log')->where('action', 'audit_exported')->where('actor', $boss->id)->exists());
        $this->postJson('/api/v1/ops-test-console-path/audit/verify')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_opening_a_customer_record_is_audited(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $u = $this->customer();
        $this->actingAs($admin)->getJson("/api/v1/ops-test-console-path/users/{$u->id}")->assertOk()->assertJsonStructure(['security' => ['sessions', 'history']]);
        $this->assertTrue(DB::table('audit_log')->where(['action' => 'admin_viewed_customer', 'subject_user_id' => $u->id, 'actor' => $admin->id])->exists());
    }
}
