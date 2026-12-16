<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Pipstream\Accounts;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\Security\StaffTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin → My profile, and the authenticator steps every staff member passes before the admin
 * console opens (setup on first visit, a code once per sign-in).
 */
class ProfileController extends Controller
{
    // ---------------------------------------------------------------- before the console opens (middleware: staff)

    /** A new authenticator secret, as a QR code and as text for typing in. */
    public function setup(Request $r)
    {
        $u = $r->user();
        abort_if(StaffTwoFactor::enabled($u), 422, 'An authenticator is already set up. Replace it from My profile.');
        $s = StaffTwoFactor::begin($r, $u);

        return ['secret' => trim(chunk_split($s['secret'], 4, ' ')), 'uri' => $s['uri'], 'qr' => self::qr($s['uri']), 'account' => $u->email];
    }

    /** The first code from the new authenticator: turns it on and shows the recovery codes once. */
    public function confirm(Request $r)
    {
        $code = $r->validate(['code' => ['required', 'string', 'max:12']])['code'];
        $u = $r->user();
        $replacing = (bool) $r->session()->get('totp_replace');
        abort_if(StaffTwoFactor::enabled($u), 422, 'An authenticator is already set up.');
        $codes = StaffTwoFactor::confirm($r, $u, $code);
        if (! $codes) {
            AuditLog::record($u->id, 'staff_two_factor_setup', 'user', $u->id, outcome: 'failure');
            throw ValidationException::withMessages(['code' => 'That code doesn\'t match. Check the app shows PipStream, wait for a fresh code, and make sure your phone\'s clock is set automatically.']);
        }
        $r->session()->forget('totp_replace');
        AuditLog::record($u->id, 'staff_two_factor_enabled', 'user', $u->id, ['replaced' => $replacing]);
        Accounts::mailNow($u, new SecurityNotice('authenticator_on'));

        return ['recovery_codes' => $codes, 'profile' => $this->profile($r)];
    }

    /** Signed in before the authenticator was set up, or restored by "remember me": one code opens the console. */
    public function verify(Request $r)
    {
        $code = $r->validate(['code' => ['required', 'string', 'max:24']])['code'];
        $u = $r->user();
        if (StaffTwoFactor::locked($u)) {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Wait '.StaffTwoFactor::lockedMinutes($u).' minutes and try again.']);
        }
        $how = StaffTwoFactor::verify($u, $code);
        if (! $how) {
            LoginSessions::attempt($r, $u, 'code_failed');
            throw ValidationException::withMessages(['code' => 'That code is wrong. Use the current 6-digit code from your authenticator app, or a recovery code.']);
        }
        StaffTwoFactor::markVerified($r);
        AuditLog::record($u->id, 'staff_two_factor_verified', 'user', $u->id, ['with' => $how]);

        return ['ok' => true, 'recovery_left' => StaffTwoFactor::recoveryLeft($u)];
    }

    // ---------------------------------------------------------------- My profile (middleware: admin, so 2FA passed)

    public function show(Request $r)
    {
        return $this->profile($r);
    }

    public function update(Request $r)
    {
        $d = $r->validate(['name' => ['required', 'string', 'min:1', 'max:80']]);
        $r->user()->update(['name' => $d['name']]);
        AuditLog::record($r->user()->id, 'staff_profile_updated', 'user', $r->user()->id);

        return $this->profile($r);
    }

    /** New sign-in email: needs the current password and an authenticator code. The old address is told. */
    public function email(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($u->id)],
            'password' => ['required', 'string'], 'code' => ['required', 'string', 'max:24']]);
        $this->confirmIdentity($u, $d['password'], $d['code']);
        $old = $u->email;
        $new = strtolower($d['email']);
        if ($new === $old) {
            return $this->profile($r);
        }
        $u->forceFill(['email' => $new, 'email_verified_at' => null])->save();
        AuditLog::record($u->id, 'staff_email_changed', 'user', $u->id, ['from' => $old, 'to' => $new]);
        $tell = (new User)->forceFill(['email' => $old, 'id' => $u->id]);
        Accounts::mailNow($tell, new SecurityNotice('email_changed', ['email' => $new]));

        return $this->profile($r);
    }

    /** New password: current password + authenticator code. Other devices are signed out. */
    public function password(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['current_password' => ['required', 'string'], 'code' => ['required', 'string', 'max:24'],
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::min(10), 'confirmed', 'different:current_password']],
            ['password.different' => 'Pick a password you aren\'t using now.', 'password.confirmed' => 'The two new passwords don\'t match.']);
        $this->confirmIdentity($u, $d['current_password'], $d['code'], 'current_password');
        $u->forceFill(['password' => $d['password'], 'has_password' => true])->save();
        LoginSessions::revokeAll($u, 'password_changed', LoginSessions::current($r)?->id);
        $r->session()->regenerate();
        \Illuminate\Support\Facades\Auth::login($u, remember: true);
        StaffTwoFactor::markVerified($r);
        AuditLog::record($u->id, 'password_changed', 'user', $u->id);
        Accounts::mailNow($u, new \App\Notifications\PasswordChanged('settings'));

        return $this->profile($r);
    }

    /** Fresh recovery codes (the old ones stop working): needs an authenticator code. */
    public function recoveryCodes(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['code' => ['required', 'string', 'max:24']]);
        $this->confirmCode($u, $d['code']);
        $codes = StaffTwoFactor::regenerateRecoveryCodes($u);
        AuditLog::record($u->id, 'staff_recovery_codes_regenerated', 'user', $u->id);
        Accounts::mailNow($u, new SecurityNotice('recovery_codes'));

        return ['recovery_codes' => $codes, 'profile' => $this->profile($r)];
    }

    /**
     * Move to a new phone: password + a current code remove the old authenticator, and the setup
     * step starts again in this browser (which stays open while the new one is confirmed).
     */
    public function replace(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['password' => ['required', 'string'], 'code' => ['required', 'string', 'max:24']]);
        $this->confirmIdentity($u, $d['password'], $d['code']);
        StaffTwoFactor::clear($u);
        $r->session()->put('totp_replace', true);
        AuditLog::record($u->id, 'staff_two_factor_replacing', 'user', $u->id);

        return $this->setup($r);
    }

    private function profile(Request $r): array
    {
        $u = $r->user()->fresh();
        $current = LoginSessions::current($r)?->id;

        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role,
            'two_factor' => ['enabled' => StaffTwoFactor::enabled($u), 'since' => $u->totp_confirmed_at, 'recovery_left' => StaffTwoFactor::recoveryLeft($u)],
            'has_password' => (bool) ($u->has_password ?? true),
            'sessions' => LoginSessions::active($u, $current),
            'history' => LoginSessions::history($u, 30),
        ];
    }

    private function confirmIdentity(User $u, string $password, string $code, string $field = 'password'): void
    {
        if (! Hash::check($password, $u->password)) {
            AuditLog::record($u->id, 'staff_reauth', 'user', $u->id, outcome: 'failure');
            throw ValidationException::withMessages([$field => 'That isn\'t your current password.']);
        }
        $this->confirmCode($u, $code);
    }

    private function confirmCode(User $u, string $code): void
    {
        if (StaffTwoFactor::locked($u)) {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Wait '.StaffTwoFactor::lockedMinutes($u).' minutes and try again.']);
        }
        if (! StaffTwoFactor::verify($u, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is wrong. Use the current code from your authenticator app.']);
        }
    }

    /** The otpauth link as an SVG QR code (data: URI), drawn on the server so the secret never leaves PipStream. */
    public static function qr(string $uri): string
    {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(220, 1),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd,
        );

        return 'data:image/svg+xml;base64,'.base64_encode((new \BaconQrCode\Writer($renderer))->writeString($uri));
    }
}
