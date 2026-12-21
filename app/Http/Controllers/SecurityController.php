<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Notifications\SecurityNotice;
use App\Pipstream\Accounts;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\Security\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Settings → Security: two-step sign-in, signed-in devices and sign-in history (the customer's own only). */
class SecurityController extends Controller
{
    public function show(Request $r)
    {
        $u = $r->user();
        $current = LoginSessions::current($r)?->id;

        return [
            'email' => $u->email,
            'email_verified' => $u->email_verified_at !== null,
            'two_factor' => ['email' => TwoFactor::enabled($u), 'since' => $u->two_factor_email_at, 'masked' => TwoFactor::maskEmail($u->email)],
            'sessions' => LoginSessions::active($u, $current),
            'history' => LoginSessions::history($u, 50),
            'retention_days' => (int) config('pipstream.login_history_days'),
            'has_password' => (bool) $u->has_password,
            'google' => ['available' => app(\App\Pipstream\Security\Google\GoogleClient::class)->configured(),
                'email' => $u->socialAccounts()->where('provider', 'google')->value('email'),
                'linked' => $u->socialAccounts()->where('provider', 'google')->exists()],
        ];
    }

    /** "Resend" on the confirm-your-email banner. */
    public function resendVerify(Request $r)
    {
        $u = $r->user();
        if ($u->email_verified_at !== null) {
            return ['ok' => true, 'verified' => true];
        }
        \App\Pipstream\Security\EmailLinks::sendVerify($u);

        return ['ok' => true, 'verified' => false, 'email' => $u->email];
    }

    /** Change the sign-in email: needs the password; nothing changes until the link sent to the new address is opened. */
    public function changeEmail(Request $r)
    {
        $d = $r->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string']]);
        $u = $r->user();
        $new = mb_strtolower(trim($d['email']));
        if (! ($u->has_password ?? true)) {
            throw ValidationException::withMessages(['password' => 'Set a password first (Settings → Password), then change your email.']);
        }
        if (! Hash::check($d['password'], $u->password)) {
            AuditLog::record($u->id, 'email_change_requested', 'user', $u->id, outcome: 'failure', reason: 'wrong password');
            throw ValidationException::withMessages(['password' => 'That isn\'t your current password.']);
        }
        if ($new === mb_strtolower($u->email)) {
            throw ValidationException::withMessages(['email' => 'That is already your email.']);
        }
        if (\App\Models\User::whereRaw('lower(email) = ?', [$new])->exists()) {
            throw ValidationException::withMessages(['email' => 'That email is already used by another PipStream account.']);
        }
        \App\Pipstream\Security\EmailLinks::sendChange($u, $new);
        AuditLog::record($u->id, 'email_change_requested', 'user', $u->id, ['to' => $new]);

        return ['ok' => true, 'email' => $new, 'hours' => \App\Pipstream\Security\EmailLinks::HOURS];
    }

    /** Email a code to confirm turning two-step sign-in on or off. Turning it off also needs the password. */
    public function sendCode(Request $r)
    {
        $d = $r->validate(['purpose' => ['required', 'in:enable,disable'], 'password' => ['required_if:purpose,disable', 'nullable', 'string']]);
        $u = $r->user();
        if ($d['purpose'] === 'enable' && TwoFactor::enabled($u)) {
            throw ValidationException::withMessages(['code' => 'Two-step sign-in is already on.']);
        }
        if ($d['purpose'] === 'disable' && ! Hash::check((string) $d['password'], $u->password)) {
            throw ValidationException::withMessages(['password' => 'That isn\'t your current password.']);
        }
        TwoFactor::issue($u, $d['purpose'], $r->ip());

        return ['ok' => true, 'email' => TwoFactor::maskEmail($u->email), 'minutes' => TwoFactor::CODE_MINUTES];
    }

    public function enable(Request $r)
    {
        $code = $r->validate(['code' => ['required', 'string', 'max:12']])['code'];
        $u = $r->user();
        if (! TwoFactor::verify($u, 'enable', $code)) {
            AuditLog::record($u->id, 'two_factor_enable', 'user', $u->id, outcome: 'failure');
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired.']);
        }
        // the code reached their inbox, so the address is theirs
        $u->forceFill(['two_factor_email_at' => now(), 'email_verified_at' => $u->email_verified_at ?? now()])->save();
        AuditLog::record($u->id, 'two_factor_enabled', 'user', $u->id, ['method' => 'email']);
        Accounts::mailNow($u, new SecurityNotice('two_factor_on'));

        return $this->show($r);
    }

    public function disable(Request $r)
    {
        $d = $r->validate(['code' => ['required', 'string', 'max:12'], 'password' => ['required', 'string']]);
        $u = $r->user();
        if (! Hash::check($d['password'], $u->password) || ! TwoFactor::verify($u, 'disable', $d['code'])) {
            AuditLog::record($u->id, 'two_factor_disable', 'user', $u->id, outcome: 'failure');
            throw ValidationException::withMessages(['code' => 'The password or code is wrong, or the code has expired.']);
        }
        $u->forceFill(['two_factor_email_at' => null])->save();
        AuditLog::record($u->id, 'two_factor_disabled', 'user', $u->id, ['method' => 'email']);
        Accounts::mailNow($u, new SecurityNotice('two_factor_off'));

        return $this->show($r);
    }

    public function revoke(Request $r, string $id)
    {
        abort_unless(LoginSessions::revoke($r->user(), $id), 404, 'That session is not signed in.');
        AuditLog::record($r->user()->id, 'session_revoked', 'login_session', $id);

        return $this->show($r);
    }

    /** "Sign out everywhere else": keeps this browser, ends the rest, invalidates remember-me cookies. */
    public function revokeOthers(Request $r)
    {
        $u = $r->user();
        $current = LoginSessions::current($r);
        $n = LoginSessions::revokeAll($u, 'revoked_all', $current?->id);
        // this browser stays signed in: its remember cookie was just invalidated, so issue a fresh one
        \Illuminate\Support\Facades\Auth::login($u, remember: true);
        AuditLog::record($u->id, 'sessions_revoked', 'user', $u->id, ['count' => $n]);
        if ($n > 0) {
            Accounts::mailNow($u, new SecurityNotice('sessions_revoked'));
        }

        return $this->show($r);
    }
}
