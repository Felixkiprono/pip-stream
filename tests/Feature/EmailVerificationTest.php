<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function tokenOf(VerifyEmail $n): string
    {
        parse_str((string) parse_url($n->url, PHP_URL_QUERY), $q);

        return $q['token'];
    }

    public function test_sign_up_sends_a_link_that_confirms_the_email_once(): void
    {
        Notification::fake();
        $this->postJson('/api/v1/auth/register', ['name' => 'Amina', 'email' => 'amina@example.com', 'password' => 'long-password-1',
            'accept_terms' => true])->assertOk()->assertJsonPath('user.email_verified', false);
        $u = User::where('email', 'amina@example.com')->first();
        $sent = null;
        Notification::assertSentTo($u, VerifyEmail::class, function (VerifyEmail $n) use (&$sent) {
            $sent = $n;

            return $n->purpose === 'verify' && str_contains($n->url, '/verify-email?token=');
        });
        $this->assertStringNotContainsString($this->tokenOf($sent), (string) DB::table('email_verifications')->value('token_hash'));

        $this->postJson('/api/v1/auth/verify-email', ['token' => $this->tokenOf($sent)])->assertOk()->assertJsonPath('purpose', 'verify');
        $this->assertNotNull($u->fresh()->email_verified_at);
        $this->postJson('/api/v1/auth/verify-email', ['token' => $this->tokenOf($sent)])->assertStatus(422);
    }

    public function test_resend_is_limited_and_expired_links_fail(): void
    {
        Notification::fake();
        $u = $this->customer();
        $this->actingAs($u)->postJson('/api/v1/security/email/verify')->assertOk();
        $this->postJson('/api/v1/security/email/verify')->assertStatus(422);
        $sent = null;
        Notification::assertSentTo($u, VerifyEmail::class, function ($n) use (&$sent) { $sent = $n; return true; });
        DB::table('email_verifications')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/auth/verify-email', ['token' => $this->tokenOf($sent)])->assertStatus(422);
        $this->assertNull($u->fresh()->email_verified_at);
    }

    public function test_changing_email_needs_the_password_and_the_new_inbox(): void
    {
        Notification::fake();
        $u = $this->customer(['email' => 'old@example.com', 'password' => 'right-password']);
        $this->customer(['email' => 'taken@example.com']);
        $this->actingAs($u)->postJson('/api/v1/security/email/change', ['email' => 'new@example.com', 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/security/email/change', ['email' => 'Taken@example.com', 'password' => 'right-password'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/security/email/change', ['email' => 'New@Example.com', 'password' => 'right-password'])->assertOk();
        $this->assertSame('old@example.com', $u->fresh()->email); // nothing changes until the link is opened

        $sent = null;
        Notification::assertSentTo(new AnonymousNotifiable, VerifyEmail::class, function ($n, $ch, $to) use (&$sent) {
            $sent = $n;

            return $n->purpose === 'change' && $to->routes['mail'] === 'new@example.com';
        });
        $this->postJson('/api/v1/auth/verify-email', ['token' => $this->tokenOf($sent)])->assertOk()->assertJsonPath('email', 'new@example.com');
        $this->assertSame('new@example.com', $u->fresh()->email);
        $this->assertNotNull($u->fresh()->email_verified_at);
        Notification::assertSentTo(new AnonymousNotifiable, SecurityNotice::class,
            fn ($n, $ch, $to) => $n->kind === 'email_changed' && $to->routes['mail'] === 'old@example.com');
        $this->assertTrue(DB::table('audit_log')->where('action', 'email_changed')->exists());
    }
}
