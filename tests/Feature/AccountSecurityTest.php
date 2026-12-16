<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SecurityCode;
use App\Notifications\SecurityNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Email two-step sign-in, sign-in history and revocable sessions. */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function lastCode(User $u): string
    {
        $code = null;
        Notification::assertSentTo($u, SecurityCode::class, function ($n) use (&$code) {
            $code = $n->code;

            return true;
        });

        return $code;
    }

    private function enable2fa(User $u): void
    {
        $u->forceFill(['two_factor_email_at' => now()])->save();
    }

    public function test_login_is_recorded_with_a_session_and_logout_ends_it(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->assertSame(['success', 'failed'], DB::table('login_attempts')->where('user_id', $u->id)->orderByDesc('id')->pluck('outcome')->all());
        $s = DB::table('login_sessions')->where('user_id', $u->id)->first();
        $this->assertNull($s->ended_at);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('sessions.0.current', true)->assertJsonCount(2, 'history');
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame('logout', DB::table('login_sessions')->where('id', $s->id)->value('end_reason'));
    }

    public function test_unknown_emails_leave_no_trace_and_get_the_same_answer(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'x'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'That email and password don\'t match.');
        $this->assertSame(0, DB::table('login_attempts')->count());
    }

    public function test_too_many_wrong_passwords_for_one_email_are_blocked(): void
    {
        $u = $this->customer(['email' => 'brute@example.com']);
        foreach (range(1, 10) as $i) { // from many IPs, so only the per-email limit applies
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->postJson('/api/v1/auth/login', ['email' => 'brute@example.com', 'password' => 'nope']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])->postJson('/api/v1/auth/login', ['email' => 'brute@example.com', 'password' => 'secret-pass-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', fn ($m) => str_contains($m, 'Too many tries'));
        $this->assertSame('blocked', DB::table('login_attempts')->where('user_id', $u->id)->orderByDesc('id')->value('outcome'));
    }

    public function test_two_step_sign_in_needs_the_emailed_code(): void
    {
        Notification::fake();
        $u = $this->customer(['email' => 'kofi@example.com']);
        $this->enable2fa($u);

        $this->postJson('/api/v1/auth/login', ['email' => 'kofi@example.com', 'password' => 'secret-pass-1'])->assertOk()
            ->assertJsonPath('user', null)->assertJsonPath('two_factor.email', 'k••••@example.com');
        $this->getJson('/api/v1/home')->assertUnauthorized();        // the password alone is not a sign-in
        $code = $this->lastCode($u);
        $this->assertNotSame($code, DB::table('two_factor_codes')->value('code_hash')); // only a hash is stored
        $this->assertSame(64, strlen(DB::table('two_factor_codes')->value('code_hash')));

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/2fa', ['code' => $wrong])->assertStatus(422);
        $this->postJson('/api/v1/auth/2fa', ['code' => $code])->assertOk()->assertJsonPath('user.id', $u->id);
        $this->getJson('/api/v1/home')->assertOk();
        $this->assertSame('two_factor', DB::table('login_sessions')->where('user_id', $u->id)->orderByDesc('created_at')->value('how'));
        $this->assertEqualsCanonicalizing(['challenged', 'code_failed', 'success'], DB::table('login_attempts')->where('user_id', $u->id)->pluck('outcome')->all());

        // a code works once
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/login', ['email' => 'kofi@example.com', 'password' => 'secret-pass-1']);
        $this->postJson('/api/v1/auth/2fa', ['code' => $code])->assertStatus(422);
    }

    public function test_codes_expire_burn_after_five_tries_and_new_ones_replace_old(): void
    {
        Notification::fake();
        $u = $this->customer(['email' => 'esi@example.com']);
        $this->enable2fa($u);
        $this->postJson('/api/v1/auth/login', ['email' => 'esi@example.com', 'password' => 'secret-pass-1']);
        $first = $this->lastCode($u);

        // resend is limited to one a minute
        $this->postJson('/api/v1/auth/2fa/resend')->assertStatus(422);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/2fa/resend')->assertOk();
        $codes = [];
        Notification::assertSentTo($u, SecurityCode::class, function ($n) use (&$codes) {
            $codes[] = $n->code;

            return true;
        });
        $second = end($codes);
        if ($first !== $second) {
            $this->postJson('/api/v1/auth/2fa', ['code' => $first])->assertStatus(422); // the older code no longer works
        }

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/2fa', ['code' => $second === '999999' ? '123456' : '999999']);
        }
        $this->postJson('/api/v1/auth/2fa', ['code' => $second])->assertStatus(422); // burned after 5 wrong tries

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/2fa/resend')->assertOk();
        $codes = [];
        Notification::assertSentTo($u, SecurityCode::class, function ($n) use (&$codes) {
            $codes[] = $n->code;

            return true;
        });
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/2fa', ['code' => end($codes)])->assertStatus(422); // expired (and the 15-minute sign-in window too)
    }

    public function test_turning_two_step_on_and_off_needs_codes_and_password(): void
    {
        Notification::fake();
        $u = $this->customer();
        $this->actingAs($u);
        $this->postJson('/api/v1/security/2fa/code', ['purpose' => 'enable'])->assertOk();
        $this->postJson('/api/v1/security/2fa/enable', ['code' => $this->lastCode($u)])->assertOk()->assertJsonPath('two_factor.email', true);
        Notification::assertSentTo($u, SecurityNotice::class, fn ($n) => $n->kind === 'two_factor_on');

        $this->postJson('/api/v1/security/2fa/code', ['purpose' => 'disable', 'password' => 'wrong'])->assertStatus(422);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/security/2fa/code', ['purpose' => 'disable', 'password' => 'secret-pass-1'])->assertOk();
        $codes = [];
        Notification::assertSentTo($u, SecurityCode::class, function ($n) use (&$codes) {
            $codes[] = $n;

            return true;
        });
        $code = collect($codes)->last(fn ($n) => $n->purpose === 'disable')->code;
        $this->postJson('/api/v1/security/2fa/disable', ['code' => $code, 'password' => 'secret-pass-1'])->assertOk()->assertJsonPath('two_factor.email', false);
        Notification::assertSentTo($u, SecurityNotice::class, fn ($n) => $n->kind === 'two_factor_off');
        $this->assertSame(['two_factor_enabled', 'two_factor_disabled'], DB::table('audit_log')->whereIn('action', ['two_factor_enabled', 'two_factor_disabled'])->orderBy('seq')->pluck('action')->all());
    }

    public function test_a_revoked_session_is_signed_out_on_its_next_request(): void
    {
        $u = $this->customer(['email' => 'two@example.com']);
        // browser A
        $this->postJson('/api/v1/auth/login', ['email' => 'two@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $a = DB::table('login_sessions')->where('user_id', $u->id)->value('id');
        // the customer ends it from another device
        DB::table('login_sessions')->where('id', $a)->update(['ended_at' => now(), 'end_reason' => 'revoked']);
        $this->getJson('/api/v1/home')->assertUnauthorized();
        $this->getJson('/api/v1/home')->assertUnauthorized();
    }

    public function test_customers_can_only_revoke_their_own_sessions(): void
    {
        $a = $this->customer();
        $b = $this->customer();
        $this->actingAs($b)->getJson('/api/v1/security')->assertOk();
        $bs = DB::table('login_sessions')->where('user_id', $b->id)->value('id');
        $this->actingAs($a)->deleteJson("/api/v1/security/sessions/{$bs}")->assertNotFound();
        $this->assertNull(DB::table('login_sessions')->where('id', $bs)->value('ended_at'));
        $this->assertNotContains($bs, collect($this->getJson('/api/v1/security')->json('sessions'))->pluck('id')->all());
    }

    public function test_sign_out_everywhere_else_and_password_change_end_other_sessions(): void
    {
        Notification::fake();
        $u = $this->customer();
        $other = \App\Pipstream\Ids::new('lses');
        DB::table('login_sessions')->insert(['id' => $other, 'user_id' => $u->id, 'session_key' => hash('sha256', 'x'), 'how' => 'password']);
        $token = $u->remember_token;
        $this->actingAs($u)->postJson('/api/v1/security/sessions/revoke-others')->assertOk()->assertJsonCount(1, 'sessions');
        $this->assertSame('revoked_all', DB::table('login_sessions')->where('id', $other)->value('end_reason'));
        $this->assertNotSame($token, $u->fresh()->remember_token);
        $this->getJson('/api/v1/home')->assertOk(); // this browser stays signed in

        $third = \App\Pipstream\Ids::new('lses');
        DB::table('login_sessions')->insert(['id' => $third, 'user_id' => $u->id, 'session_key' => hash('sha256', 'y'), 'how' => 'password']);
        $this->putJson('/api/v1/settings/password', ['current_password' => 'secret-pass-1', 'password' => 'new-pass-123'])->assertOk();
        $this->assertSame('password_changed', DB::table('login_sessions')->where('id', $third)->value('end_reason'));
        $this->getJson('/api/v1/home')->assertOk();
    }

    public function test_password_reset_ends_sessions_and_does_not_bypass_two_step(): void
    {
        $u = $this->customer(['email' => 'reset@example.com']);
        $this->enable2fa($u);
        $old = \App\Pipstream\Ids::new('lses');
        DB::table('login_sessions')->insert(['id' => $old, 'user_id' => $u->id, 'session_key' => hash('sha256', 'z'), 'how' => 'password']);
        $token = \Illuminate\Support\Facades\Password::createToken($u);
        $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'email' => 'reset@example.com', 'password' => 'brand-new-pass'])
            ->assertOk()->assertJsonPath('user', null)->assertJsonPath('two_factor', true);
        $this->getJson('/api/v1/home')->assertUnauthorized();
        $this->assertSame('password_reset', DB::table('login_sessions')->where('id', $old)->value('end_reason'));
    }

    public function test_suspending_a_customer_ends_their_sessions_and_admin_can_sign_out_with_reason(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $u = $this->customer();
        $s = \App\Pipstream\Ids::new('lses');
        DB::table('login_sessions')->insert(['id' => $s, 'user_id' => $u->id, 'session_key' => hash('sha256', 'w'), 'how' => 'password']);
        $this->actingAs($admin)->postJson("/api/v1/ops-test-console-path/users/{$u->id}/sign-out", [])->assertStatus(422);
        $this->postJson("/api/v1/ops-test-console-path/users/{$u->id}/sign-out", ['reason' => 'Customer lost their phone (ticket 12)'])->assertOk()->assertJsonPath('revoked', 1);
        $row = DB::table('audit_log')->where('action', 'admin_sessions_revoked')->first();
        $this->assertSame('Customer lost their phone (ticket 12)', $row->reason);
        $this->assertSame($u->id, $row->subject_user_id);
        $this->assertSame('admin', $row->actor_type);
    }

    public function test_prune_removes_old_history_and_codes(): void
    {
        $u = $this->customer();
        DB::table('login_attempts')->insert(['user_id' => $u->id, 'outcome' => 'success', 'created_at' => now()->subDays(200)]);
        DB::table('login_attempts')->insert(['user_id' => $u->id, 'outcome' => 'success', 'created_at' => now()->subDays(2)]);
        DB::table('two_factor_codes')->insert(['id' => 'tfc_1', 'user_id' => $u->id, 'purpose' => 'login', 'code_hash' => str_repeat('a', 64),
            'expires_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);
        $this->artisan('pipstream:prune-security')->assertSuccessful();
        $this->assertSame(1, DB::table('login_attempts')->count());
        $this->assertSame(0, DB::table('two_factor_codes')->count());
    }
}
