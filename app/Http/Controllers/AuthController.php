<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Pipstream\Accounts;
use App\Pipstream\Legal;
use App\Pipstream\Security\Google\GoogleSignIn;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\Security\StaffTwoFactor;
use App\Pipstream\Security\TwoFactor;
use App\Pipstream\Visitors;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public static function present(?User $u, Accounts $accounts): ?array
    {
        if (! $u) {
            return null;
        }

        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role,
            'founding' => $accounts->founding($u)['number'] ?? null, 'onboarding' => $accounts->onboarding($u), 'plan' => $accounts->plan($u),
            'beta' => config('pipstream.beta'), 'legal_outstanding' => Legal::outstanding($u), 'two_factor' => TwoFactor::enabled($u),
            'has_password' => (bool) ($u->has_password ?? true), 'email_verified' => $u->email_verified_at !== null]
            + (\App\Pipstream\Algorithm::allowed($u) ? ['algorithm' => true] : []) // sees the strategy in a channel's settings
            + ($u->isStaff() ? ['admin_path' => \App\Pipstream\AdminPath::path()] : []); // staff only: where their console is
    }

    public function me(Request $r, Accounts $accounts)
    {
        if ($r->user() && $r->user()->status === 'suspended') { // suspended: sign out
            Auth::guard('web')->logout();
            $r->session()->invalidate();

            return ['user' => null];
        }
        if ($r->user()) {
            $accounts->ensureFounding($r->user());
        }

        $user = self::present($r->user(), $accounts);
        if ($user) {
            // for local touches (phone prefix, payment methods): Settings, else the IP; null means global
            $user['country'] = \App\Pipstream\Locale::country($r);
            $user['country_chosen'] = \App\Pipstream\Locale::valid($r->user()->country);
            // staff: ok | setup (no authenticator yet) | verify (this browser hasn't entered a code)
            $user['staff_2fa'] = StaffTwoFactor::state($r, $r->user());
        }

        return ['user' => $user];
    }

    /** Public: how many founding (free-for-life) spots are left, for the landing page. */
    public function founding()
    {
        $slots = (int) config('pipstream.founding_slots');

        return ['slots' => $slots, 'left' => max(0, $slots - User::whereNotNull('founding_number')->count())];
    }

    public function register(Request $r, Accounts $accounts)
    {
        $data = $r->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', Password::min(8)],
            'accept_terms' => ['accepted'],
        ], ['accept_terms.accepted' => 'Please accept the Terms, Privacy Policy and Risk Disclosure to continue.']);
        unset($data['accept_terms']);
        $data['email'] = strtolower($data['email']);
        $user = User::create($data + ['role' => 'customer']);
        // what they agreed to and when: kept as the record of acceptance
        Legal::record($user, Legal::REQUIRED, $r->ip(), 'signup');
        $accounts->onboard($user);
        \App\Pipstream\Security\EmailLinks::sendVerify($user); // confirm the address (never blocks the sign-up)
        Visitors::claim($r, $user->id);
        Auth::login($user, remember: true);
        $r->session()->regenerate();
        LoginSessions::start($r, $user, 'password');

        return ['user' => self::present($user, $accounts)];
    }

    /**
     * Password first. With two-step sign-in on, a correct password only emails a code: the
     * browser is signed in by verifyCode(). Wrong passwords for one email are limited to
     * 10 per 15 minutes (counted by email, so the answer is the same whether or not it has an account).
     */
    public function login(Request $r, Accounts $accounts)
    {
        return $this->passwordStep($r, $accounts, staff: false);
    }

    /** The admin console's own sign-in (at the hidden AdminPath): staff accounts only. */
    public function adminLogin(Request $r, Accounts $accounts)
    {
        return $this->passwordStep($r, $accounts, staff: true);
    }

    /**
     * Staff sign in only at the admin path and customers only at /login: the wrong door gets the
     * same answer as a wrong password, so neither page tells anyone who is staff.
     */
    private function passwordStep(Request $r, Accounts $accounts, bool $staff)
    {
        $data = $r->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = strtolower($data['email']);
        $u = User::where('email', $email)->first();
        $limit = 'login-email:'.hash('sha256', $email);
        if (RateLimiter::tooManyAttempts($limit, 10)) {
            if ($u) {
                LoginSessions::attempt($r, $u, 'blocked');
            }
            throw ValidationException::withMessages(['email' => 'Too many tries. Wait '.max(1, (int) ceil(RateLimiter::availableIn($limit) / 60)).' minutes, or reset your password.']);
        }
        $wrongDoor = $u && $u->isStaff() !== $staff;
        if ($wrongDoor || ! Auth::validate(['email' => $email, 'password' => $data['password'], 'status' => 'active'])) {
            RateLimiter::hit($limit, 900);
            if ($u) {
                LoginSessions::attempt($r, $u, 'failed');
            }
            throw ValidationException::withMessages(['email' => 'That email and password don\'t match.']);
        }
        RateLimiter::clear($limit);
        if (StaffTwoFactor::enabled($u) || TwoFactor::enabled($u)) {
            return ['user' => null, 'two_factor' => self::challenge($r, $u)];
        }

        return $this->signIn($r, $u, $accounts, 'password');
    }

    /**
     * Starts the code step for an account whose first factor was its password or Google: the
     * authenticator app for staff who set one up, otherwise an emailed code.
     */
    public static function challenge(Request $r, User $u, string $via = 'password'): array
    {
        $app = StaffTwoFactor::enabled($u);
        $r->session()->put('2fa', ['user_id' => $u->id, 'at' => now()->timestamp, 'via' => $via, 'method' => $app ? 'app' : 'email']);
        LoginSessions::attempt($r, $u, 'challenged');
        if ($app) {
            return ['method' => 'app'];
        }
        try {
            TwoFactor::issue($u, 'login', $r->ip());
        } catch (ValidationException) {
            // a code was sent less than a minute ago: that one still works
        }

        return ['method' => 'email', 'email' => TwoFactor::maskEmail($u->email), 'minutes' => TwoFactor::CODE_MINUTES];
    }

    /** The code step waiting in this browser (after "Continue with Google" with two-step sign-in on). */
    public function pendingCode(Request $r)
    {
        $p = $r->session()->get('2fa');
        $u = $p && now()->timestamp - $p['at'] < 900 ? User::where('id', $p['user_id'])->where('status', 'active')->first() : null;

        if ($u && ($p['method'] ?? 'email') === 'app') {
            return ['two_factor' => ['method' => 'app']];
        }

        return ['two_factor' => $u ? ['method' => 'email', 'email' => TwoFactor::maskEmail($u->email), 'minutes' => TwoFactor::CODE_MINUTES] : null];
    }

    /** Second step: the authenticator (or recovery) code for staff, else the emailed code. */
    public function verifyCode(Request $r, Accounts $accounts)
    {
        $code = $r->validate(['code' => ['required', 'string', 'max:24']])['code'];
        $u = $this->pending($r);
        if (($r->session()->get('2fa')['method'] ?? 'email') === 'app') {
            if (StaffTwoFactor::locked($u)) {
                LoginSessions::attempt($r, $u, 'blocked');
                throw ValidationException::withMessages(['code' => 'Too many wrong codes. Wait '.StaffTwoFactor::lockedMinutes($u).' minutes and try again.']);
            }
            $how = StaffTwoFactor::verify($u, $code);
            if (! $how) {
                LoginSessions::attempt($r, $u, 'code_failed');
                throw ValidationException::withMessages(['code' => 'That code is wrong. Use the current 6-digit code from your authenticator app, or a recovery code.']);
            }
            $via = $r->session()->pull('2fa')['via'] ?? 'password';
            $out = $this->signIn($r, $u, $accounts, $via === 'google' ? 'google_two_factor' : 'two_factor');
            StaffTwoFactor::markVerified($r);
            if ($how === 'recovery') {
                $out['recovery_left'] = StaffTwoFactor::recoveryLeft($u);
            }

            return $out;
        }
        if (! TwoFactor::verify($u, 'login', $code)) {
            LoginSessions::attempt($r, $u, 'code_failed');
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Check the latest email, or ask for a new code.']);
        }
        $via = $r->session()->pull('2fa')['via'] ?? 'password';

        return $this->signIn($r, $u, $accounts, $via === 'google' ? 'google_two_factor' : 'two_factor');
    }

    public function resendCode(Request $r)
    {
        $u = $this->pending($r);
        if (($r->session()->get('2fa')['method'] ?? 'email') === 'app') {
            throw ValidationException::withMessages(['code' => 'Open your authenticator app for the code. Lost it? Use one of your recovery codes.']);
        }
        TwoFactor::issue($u, 'login', $r->ip());

        return ['ok' => true, 'email' => TwoFactor::maskEmail($u->email)];
    }

    /** The account waiting for its code; the password step must be less than 15 minutes old. */
    private function pending(Request $r): User
    {
        $p = $r->session()->get('2fa');
        $u = $p && now()->timestamp - $p['at'] < 900 ? User::where('id', $p['user_id'])->where('status', 'active')->first() : null;
        if (! $u) {
            $r->session()->forget('2fa');
            throw ValidationException::withMessages(['code' => 'Your sign-in timed out. Enter your email and password again.']);
        }

        return $u;
    }

    public function signIn(Request $r, User $u, Accounts $accounts, string $how): array
    {
        $pendingGoogle = $r->session()->get(GoogleSignIn::PENDING_LINK);
        Auth::login($u, remember: true);
        $r->session()->regenerate();
        LoginSessions::start($r, $u, $how);
        if ($pendingGoogle && $how !== 'google') { // "sign in with your password once to connect Google"
            app(GoogleSignIn::class)->finishPending($r, $u);
        }
        $this->signInNotice($r);

        return ['user' => self::present($u, $accounts)];
    }

    /** "New sign-in" in the customer's PipStream bot chat, with an "It wasn't me" button. Sent after the response. */
    private function signInNotice(Request $r): void
    {
        $u = $r->user();
        $ua = (string) $r->userAgent();
        $device = (str_contains($ua, 'iPhone') ? 'iPhone' : (str_contains($ua, 'Android') ? 'Android phone' : (str_contains($ua, 'Mac') ? 'Mac'
            : (str_contains($ua, 'Windows') ? 'Windows computer' : 'a browser'))));
        $text = "🔐 New sign-in to PipStream\n".now()->utc()->format('j M, H:i').' UTC · '.$device.' · IP '.$r->ip()
            ."\n\nIf this was you, there is nothing to do.";
        \Illuminate\Support\defer(fn () => \App\Pipstream\Bot\Bot::quietly(fn () => \App\Pipstream\Bot\Bot::toUser($u, $text, [['🔒 It wasn\'t me' => 'sec:lock']])));
    }

    /** "Forgot password": always the same answer, so it can't be used to find out who has an account. */
    public function forgot(Request $r)
    {
        $email = strtolower($r->validate(['email' => ['required', 'email']])['email']);
        $status = PasswordBroker::sendResetLink(['email' => $email, 'status' => 'active']);
        if ($status === PasswordBroker::RESET_THROTTLED) {
            throw ValidationException::withMessages(['email' => 'We just sent a link. Check your inbox, or try again in a minute.']);
        }

        return ['ok' => true, 'message' => 'If that email has a PipStream account, a reset link is on its way.'];
    }

    public function reset(Request $r, Accounts $accounts)
    {
        $data = $r->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', Password::min(8)],
        ]);
        $data['email'] = strtolower($data['email']);
        $status = PasswordBroker::reset($data, function (User $user, string $password) {
            // the link came through their inbox, so the address is theirs
            $user->forceFill(['password' => $password, 'has_password' => true, 'remember_token' => Str::random(60),
                'email_verified_at' => $user->email_verified_at ?? now()])->save();
            event(new PasswordReset($user));
            Accounts::mailNow($user, new PasswordChanged('reset'));
        });
        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired. Ask for a new one.']);
        }
        $user = User::where('email', $data['email'])->first();
        // a new password signs out every browser that knew the old one
        LoginSessions::revokeAll($user, 'password_reset');
        AuditLog::record($user->id, 'password_reset', 'user', $user->id);
        // With two-step sign-in on, the reset link alone does not sign in: the link and the code
        // would come from the same inbox, so the customer signs in normally (password + code).
        if ($user->status === 'active' && ! TwoFactor::enabled($user) && ! StaffTwoFactor::enabled($user)) {
            Auth::login($user, remember: true);
            $r->session()->regenerate();
            LoginSessions::start($r, $user, 'reset');
        }

        return ['user' => self::present(Auth::user(), $accounts), 'two_factor' => TwoFactor::enabled($user) || StaffTwoFactor::enabled($user)];
    }

    /** Accept the current version of updated documents (an explicit tick in the app). */
    /** Opened from an email link: confirm an address (after sign-up) or a new email (after a change). */
    public function verifyEmail(Request $r)
    {
        $token = $r->validate(['token' => ['required', 'string', 'size:40']])['token'];

        return \App\Pipstream\Security\EmailLinks::confirm($token) + ['ok' => true];
    }

    public function acceptLegal(Request $r, Accounts $accounts)
    {
        $d = $r->validate(['documents' => ['required', 'array'], 'documents.*' => ['in:'.implode(',', Legal::REQUIRED)], 'accept' => ['accepted']],
            ['accept.accepted' => 'Tick the box to confirm you have read the updated documents.']);
        Legal::record($r->user(), $d['documents'], $r->ip(), 'update');

        return ['user' => self::present($r->user()->fresh(), $accounts)];
    }

    public function logout(Request $r)
    {
        LoginSessions::end($r, 'logout');
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return ['ok' => true];
    }
}
