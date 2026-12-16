<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Notifications\StaffInvite;
use App\Pipstream\Security\StaffTwoFactor;
use App\Pipstream\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Hidden admin path, staff sign-in with an authenticator app, staff roles, profile and team. */
class StaffSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const A = '/api/v1/ops-test-console-path';

    private function boss(): User
    {
        return User::forceCreate(['name' => 'Felix', 'email' => 'boss@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
    }

    private function codeFor(User $u, int $offset = 0): string
    {
        return Totp::code($u->fresh()->totp_secret, Totp::step() + $offset);
    }

    public function test_totp_matches_the_rfc_6238_test_vector(): void
    {
        $secret = Totp::base32('12345678901234567890');
        // RFC 6238 appendix B, SHA1, T = 59 s -> 94287082 (8 digits); 6 digits: 287082
        $this->assertSame('287082', Totp::code($secret, Totp::step(59)));
        $this->assertSame('12345678901234567890', Totp::unbase32($secret));
        $this->assertNull(Totp::match($secret, '287082', Totp::step(59), 59)); // same step twice: refused
    }

    public function test_obvious_admin_paths_are_404_and_the_hidden_one_serves_the_console(): void
    {
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/users')->assertNotFound();
        $this->get('/superadmin')->assertNotFound();
        $this->getJson('/api/v1/admin/overview')->assertNotFound();
        if (is_file(public_path('spa/index.html'))) {
            $this->get('/ops-test-console-path/login')->assertOk()->assertSee('name="ps-admin"', false)
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->get('/app')->assertOk()->assertDontSee('ops-test-console-path');
        }
    }

    public function test_staff_sign_in_only_at_the_admin_path_and_customers_only_at_login(): void
    {
        $this->boss();
        $c = $this->customer(['email' => 'cust@example.com']);
        $this->postJson('/api/v1/auth/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'That email and password don\'t match.');
        $this->postJson(self::A.'/login', ['email' => 'cust@example.com', 'password' => 'secret-pass-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'That email and password don\'t match.');
        $this->assertGuest();
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])->assertOk();
    }

    public function test_first_sign_in_sets_up_the_authenticator_then_every_sign_in_needs_a_code(): void
    {
        Notification::fake();
        $boss = $this->boss();
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.staff_2fa', 'setup')->assertJsonPath('user.admin_path', '/ops-test-console-path');
        $this->getJson(self::A.'/overview')->assertForbidden()->assertJsonPath('two_factor', 'setup');

        $setup = $this->getJson(self::A.'/two-factor/setup')->assertOk()->json();
        $this->assertStringStartsWith('otpauth://totp/PipStream%3Aboss%40example.com?secret=', $setup['uri']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr']);
        $secret = str_replace(' ', '', $setup['secret']);
        $this->postJson(self::A.'/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $codes = $this->postJson(self::A.'/two-factor/confirm', ['code' => Totp::code($secret, Totp::step())])->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        Notification::assertSentTo($boss, SecurityNotice::class, fn ($n) => $n->kind === 'authenticator_on');

        $raw = DB::table('users')->where('id', $boss->id)->first();
        $this->assertStringNotContainsString($secret, (string) $raw->totp_secret);   // encrypted at rest
        $this->assertStringNotContainsString($codes[0], (string) $raw->totp_recovery_codes);
        $this->getJson(self::A.'/overview')->assertOk();

        // next sign-in: password, then the authenticator code
        $this->postJson('/api/v1/auth/logout');
        $this->travel(1)->minutes();
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()->assertJsonPath('user', null)->assertJsonPath('two_factor.method', 'app');
        $this->getJson(self::A.'/overview')->assertUnauthorized();
        $this->postJson('/api/v1/auth/2fa/resend')->assertStatus(422);       // nothing is emailed
        $this->postJson('/api/v1/auth/2fa', ['code' => '123456'])->assertStatus(422);
        $this->postJson('/api/v1/auth/2fa', ['code' => $this->codeFor($boss)])->assertOk()->assertJsonPath('user.role', 'superadmin');
        $this->getJson(self::A.'/overview')->assertOk();

        // a recovery code works once
        $this->postJson('/api/v1/auth/logout');
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->postJson('/api/v1/auth/2fa', ['code' => strtoupper($codes[3])])->assertOk()->assertJsonPath('recovery_left', 9);
        $this->postJson('/api/v1/auth/logout');
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->postJson('/api/v1/auth/2fa', ['code' => $codes[3]])->assertStatus(422);
    }

    public function test_a_code_is_single_use_and_wrong_codes_lock_the_step(): void
    {
        $boss = $this->boss();
        $boss->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();
        $code = $this->codeFor($boss);
        $this->assertSame('app', StaffTwoFactor::verify($boss->fresh(), $code));
        $this->assertFalse(StaffTwoFactor::verify($boss->fresh(), $code));       // replay
        foreach (range(1, StaffTwoFactor::MAX_FAILS) as $i) {
            StaffTwoFactor::verify($boss->fresh(), '000000');
        }
        $this->assertTrue(StaffTwoFactor::locked($boss));
        $this->assertFalse(StaffTwoFactor::verify($boss->fresh(), $this->codeFor($boss, 1))); // even a right code waits
    }

    public function test_remember_me_or_an_older_session_must_enter_a_code_before_the_console(): void
    {
        $boss = $this->boss();
        $boss->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();
        $this->keepTwoFactorOff = true;
        $this->actingAs($boss)->getJson(self::A.'/overview')->assertForbidden()->assertJsonPath('two_factor', 'verify');
        $this->postJson(self::A.'/two-factor/verify', ['code' => '000000'])->assertStatus(422);
        $this->postJson(self::A.'/two-factor/verify', ['code' => $this->codeFor($boss)])->assertOk();
        $this->getJson(self::A.'/overview')->assertOk();
    }

    public function test_roles_limit_what_staff_can_do(): void
    {
        $viewer = $this->customer(['role' => 'viewer']);
        $support = $this->customer(['role' => 'support']);
        $admin = $this->customer(['role' => 'admin']);
        $cust = $this->customer();

        $this->actingAs($viewer)->getJson(self::A.'/overview')->assertOk();
        $this->getJson(self::A.'/users')->assertOk();
        $this->postJson(self::A.'/kill-switch', ['on' => true])->assertForbidden();
        $this->postJson(self::A.'/users/'.$cust->id.'/pause', ['on' => true])->assertForbidden();
        $this->getJson(self::A.'/team')->assertForbidden();
        $this->getJson(self::A.'/profile')->assertForbidden();
        $this->getJson(self::A.'/audit')->assertForbidden();

        $this->actingAs($support)->postJson(self::A.'/kill-switch', ['on' => true])->assertForbidden();
        $this->postJson(self::A.'/users/'.$cust->id.'/status', ['status' => 'suspended'])->assertForbidden();

        $this->actingAs($admin)->postJson(self::A.'/kill-switch', ['on' => false])->assertOk();
        $this->postJson(self::A.'/users/'.$cust->id.'/role', ['role' => 'admin'])->assertForbidden(); // only the superadmin hands out roles
        $this->getJson(self::A.'/profile')->assertForbidden();
    }

    public function test_superadmin_invites_staff_changes_roles_and_removes_them(): void
    {
        Notification::fake();
        $boss = $this->boss();
        $this->actingAs($boss)->postJson(self::A.'/team', ['email' => 'Amina@Example.com', 'name' => 'Amina', 'role' => 'viewer'])
            ->assertOk()->assertJsonPath('staff.1.email', 'amina@example.com')->assertJsonPath('staff.1.pending', true);
        $amina = User::where('email', 'amina@example.com')->firstOrFail();
        $this->assertSame('viewer', $amina->role);
        $this->assertSame($boss->id, $amina->invited_by);
        Notification::assertSentTo($amina, StaffInvite::class, fn ($n) => $n->token !== null && $n->role === 'viewer');
        $this->postJson(self::A.'/team', ['email' => 'amina@example.com', 'role' => 'admin'])->assertStatus(422);
        $this->postJson(self::A.'/team', ['email' => 'x@example.com', 'role' => 'superadmin'])->assertStatus(422);

        // an existing customer is promoted, no new account
        $c = $this->customer(['email' => 'kofi@example.com']);
        $this->postJson(self::A.'/team', ['email' => 'kofi@example.com', 'role' => 'support'])->assertOk();
        $this->assertSame('support', $c->fresh()->role);

        $this->putJson(self::A.'/team/'.$amina->id, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $amina->fresh()->role);
        $this->putJson(self::A.'/team/'.$boss->id, ['role' => 'viewer'])->assertStatus(422);

        $amina->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();
        $this->postJson(self::A.'/team/'.$amina->id.'/two-factor-reset', ['reason' => 'lost phone'])->assertOk();
        $this->assertNull($amina->fresh()->totp_confirmed_at);
        $this->deleteJson(self::A.'/team/'.$amina->id)->assertOk();
        $this->assertSame('customer', $amina->fresh()->role);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'staff_removed')->count());
    }

    public function test_superadmin_profile_changes_need_the_password_and_a_code(): void
    {
        Notification::fake();
        $boss = $this->boss();
        $this->actingAs($boss)->getJson(self::A.'/profile')->assertOk()->assertJsonPath('two_factor.enabled', true);
        $this->putJson(self::A.'/profile', ['name' => 'Felix K'])->assertOk()->assertJsonPath('name', 'Felix K');
        $this->putJson(self::A.'/profile/password', ['current_password' => 'secret-pass-1', 'code' => '000000',
            'password' => 'a-new-long-pass', 'password_confirmation' => 'a-new-long-pass'])->assertStatus(422);
        $this->putJson(self::A.'/profile/password', ['current_password' => 'secret-pass-1', 'code' => $this->codeFor($boss),
            'password' => 'a-new-long-pass', 'password_confirmation' => 'a-new-long-pass'])->assertOk();
        $this->travel(31)->seconds();
        $this->putJson(self::A.'/profile/email', ['email' => 'felix@example.com', 'password' => 'a-new-long-pass', 'code' => $this->codeFor($boss)])
            ->assertOk()->assertJsonPath('email', 'felix@example.com');
        $this->travel(31)->seconds();
        $codes = $this->postJson(self::A.'/profile/recovery-codes', ['code' => $this->codeFor($boss)])->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        $this->travel(31)->seconds();
        $this->postJson(self::A.'/profile/replace-authenticator', ['password' => 'a-new-long-pass', 'code' => $this->codeFor($boss)])
            ->assertOk()->assertJsonStructure(['secret', 'uri', 'qr']);
        $this->getJson(self::A.'/overview')->assertForbidden()->assertJsonPath('two_factor', 'setup');
    }

    public function test_the_reset_command_unlocks_a_locked_out_superadmin(): void
    {
        $boss = $this->boss();
        $boss->forceFill(['totp_secret' => Totp::secret(), 'totp_confirmed_at' => now()])->save();
        $this->artisan('pipstream:staff-2fa-reset', ['email' => 'BOSS@example.com'])->assertSuccessful();
        $this->assertFalse(StaffTwoFactor::enabled($boss->fresh()));
        $this->artisan('pipstream:staff-2fa-reset', ['email' => 'nobody@example.com'])->assertFailed();
        $this->artisan('pipstream:admin-url')->expectsOutputToContain('/ops-test-console-path/login')->assertSuccessful();
        // signs in with the password alone, then sets up a new authenticator
        $this->postJson(self::A.'/login', ['email' => 'boss@example.com', 'password' => 'secret-pass-1'])->assertOk()->assertJsonPath('user.role', 'superadmin');
        $this->getJson(self::A.'/two-factor/setup')->assertOk();
    }
}
