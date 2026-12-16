<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HostingRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_joins_the_hosting_waitlist_and_superadmin_sorts_it(): void
    {
        $v = config('pipstream.hosting_terms_version');
        $u = $this->customer();
        $this->actingAs($u)->getJson('/api/v1/hosting')->assertOk()->assertJsonPath('request', null)->assertJsonPath('terms_version', $v);

        // terms must be ticked, and be the version on screen
        $this->postJson('/api/v1/hosting', ['terms_version' => $v, 'note' => 'hi'])->assertStatus(422);
        $this->postJson('/api/v1/hosting', ['accept_terms' => true, 'terms_version' => '2000-01-01'])->assertStatus(409);

        $this->postJson('/api/v1/hosting', ['accept_terms' => true, 'terms_version' => $v, 'platform' => 'mt5', 'broker' => 'Exness', 'note' => 'Want 24/7 copying'])
            ->assertOk()->assertJsonPath('request.status', 'pending')->assertJsonPath('request.terms_version', $v);
        $this->postJson('/api/v1/hosting', ['accept_terms' => true, 'terms_version' => $v])->assertStatus(409); // one open request
        $this->assertTrue(DB::table('legal_acceptances')->where(['user_id' => $u->id, 'document' => 'hosting', 'version' => $v])->exists());
        $this->assertTrue(DB::table('audit_log')->where(['action' => 'hosting_requested', 'actor' => $u->id])->exists());
        $id = DB::table('hosting_requests')->value('id');

        // customers and ordinary admins can't see the list
        $this->getJson('/api/v1/ops-test-console-path/hosting')->assertNotFound();
        $this->actingAs($this->customer(['role' => 'admin']))->getJson('/api/v1/ops-test-console-path/hosting')->assertForbidden();

        $boss = $this->customer(['role' => 'superadmin']);
        $this->actingAs($boss)->getJson('/api/v1/ops-test-console-path/hosting')->assertOk()
            ->assertJsonPath('requests.0.id', $id)->assertJsonPath('requests.0.email', $u->email)->assertJsonPath('requests.0.note', 'Want 24/7 copying');
        $this->putJson("/api/v1/ops-test-console-path/hosting/{$id}", ['status' => 'nope'])->assertStatus(422);
        $this->putJson("/api/v1/ops-test-console-path/hosting/{$id}", ['status' => 'waitlist', 'admin_note' => 'batch 1'])->assertOk();
        $row = DB::table('audit_log')->where('action', 'hosting_status_changed')->first();
        $this->assertSame($u->id, $row->subject_user_id);
        $this->assertEquals(['from' => 'pending', 'to' => 'waitlist', 'note_changed' => true], json_decode($row->detail, true));
        $this->getJson('/api/v1/ops-test-console-path/hosting?status=waitlist')->assertJsonCount(1, 'requests');

        // the customer sees the status but never the internal note, and can withdraw
        $this->actingAs($u)->getJson('/api/v1/hosting')->assertJsonPath('request.status', 'waitlist')->assertJsonMissingPath('request.admin_note');
        $this->postJson('/api/v1/hosting/withdraw')->assertOk()->assertJsonPath('request.status', 'withdrawn');
        $this->postJson('/api/v1/hosting', ['accept_terms' => true, 'terms_version' => $v])->assertOk(); // can ask again later
    }
}
