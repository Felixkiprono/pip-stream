<?php

namespace Tests\Feature;

use App\Notifications\FeedbackUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FeedbackAndLegalTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_sends_feedback_and_sees_its_status(): void
    {
        Notification::fake();
        $u = $this->customer();
        $other = $this->customer();
        $this->actingAs($u)->postJson('/api/v1/feedback', ['category' => 'nope', 'kind' => 'idea', 'message' => 'hi'])->assertStatus(422);
        $res = $this->postJson('/api/v1/feedback', ['category' => 'onboarding', 'kind' => 'problem', 'message' => 'The MT5 step confused me',
            'include_diagnostics' => true, 'page' => '/app/brokers'])->assertOk();
        $this->assertStringStartsWith('FB-', $res->json('reference'));
        $diag = json_decode(DB::table('feedback')->value('diagnostics'), true);
        $this->assertArrayHasKey('onboarding', $diag);
        $this->assertStringNotContainsString('ciphertext', json_encode($diag));
        $this->getJson('/api/v1/feedback')->assertJsonPath('feedback.0.status', 'new');
        $this->actingAs($other)->getJson('/api/v1/feedback')->assertJsonCount(0, 'feedback');

        // customers can't reach the inbox
        $this->getJson('/api/v1/ops-test-console-path/feedback')->assertNotFound();

        $admin = $this->customer(['role' => 'admin']);
        $id = DB::table('feedback')->value('id');
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/feedback')->assertJsonPath('feedback.0.id', $id);
        $this->putJson("/api/v1/ops-test-console-path/feedback/{$id}", ['status' => 'resolved', 'priority' => 'p1', 'notify' => true])->assertStatus(422); // needs a reply
        $this->putJson("/api/v1/ops-test-console-path/feedback/{$id}", ['status' => 'resolved', 'priority' => 'p1', 'admin_note' => 'internal', 'reply' => 'Fixed: the MT5 step now shows pictures.', 'notify' => true])->assertOk();
        Notification::assertSentTo($u, FeedbackUpdate::class);
        $this->actingAs($u)->getJson('/api/v1/feedback')->assertJsonPath('feedback.0.status', 'resolved')
            ->assertJsonPath('feedback.0.reply', 'Fixed: the MT5 step now shows pictures.')->assertJsonMissingPath('feedback.0.admin_note');
        $this->assertTrue(DB::table('audit_log')->where('action', 'feedback_updated')->where('subject_user_id', $u->id)->exists());
    }

    public function test_signup_records_each_document_version_and_updates_ask_again(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'A', 'email' => 'legal@example.com', 'password' => 'long-enough-1', 'accept_terms' => true])
            ->assertOk()->assertJsonPath('user.legal_outstanding', []);
        $uid = DB::table('users')->where('email', 'legal@example.com')->value('id');
        $this->assertSame(3, DB::table('legal_acceptances')->where('user_id', $uid)->count()); // terms, privacy, risk

        config(['pipstream.legal_versions.privacy' => '2027-01-01']);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.legal_outstanding', ['privacy']);
        $this->getJson('/api/v1/home')->assertOk(); // copying controls keep working until they accept
        $this->postJson('/api/v1/legal/accept', ['documents' => ['privacy']])->assertStatus(422); // no pre-ticked consent
        $this->postJson('/api/v1/legal/accept', ['documents' => ['privacy'], 'accept' => true])->assertOk()->assertJsonPath('user.legal_outstanding', []);
        $this->assertTrue(DB::table('legal_acceptances')->where(['user_id' => $uid, 'document' => 'privacy', 'version' => '2027-01-01', 'via' => 'update'])->exists());
    }
}
