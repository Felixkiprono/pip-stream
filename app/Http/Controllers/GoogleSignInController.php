<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Pipstream\Accounts;
use App\Pipstream\Security\Google\GoogleClient;
use App\Pipstream\Security\Google\GoogleSignIn;
use App\Pipstream\Security\Google\SignInRefused;
use App\Pipstream\Security\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Continue with Google": to Google and back, either to sign in (guests) or to connect Google to
 * the signed-in account (Settings → Security). The state, PKCE verifier and nonce live in this
 * browser's session only, for 15 minutes, and are used once. Adapted from NanoDeploi.
 */
class GoogleSignInController extends Controller
{
    private const SESSION = 'google.start';

    private const SECONDS = 900;

    public function __construct(private GoogleClient $google, private GoogleSignIn $signIn) {}

    /** GET /auth/google — guests only. ?terms=1 when sent from the signup form with the terms ticked. */
    public function start(Request $r): RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/app');
        }
        if (! $this->google->configured()) {
            return $this->toLogin('off');
        }

        return redirect()->away($this->begin($r, null, $r->query('terms') === '1'));
    }

    /** POST /api/v1/security/google — connect Google to the signed-in account (CSRF-protected, so no other site can start it). */
    public function connect(Request $r)
    {
        abort_unless($this->google->configured(), 422, 'Google sign-in is not set up yet.');

        return ['url' => $this->begin($r, $r->user(), false)];
    }

    /** DELETE /api/v1/security/google */
    public function disconnect(Request $r)
    {
        try {
            $this->signIn->disconnect($r->user());
        } catch (SignInRefused) {
            throw ValidationException::withMessages(['google' => 'Set a password first (Forgot password on the sign-in page), so you can still sign in without Google.']);
        }

        return app(SecurityController::class)->show($r);
    }

    private function begin(Request $r, ?User $connect, bool $terms): string
    {
        $s = ['state' => Str::random(40), 'verifier' => Str::random(64), 'nonce' => Str::random(40), 'connect' => $connect?->id, 'terms' => $terms, 'at' => now()->getTimestamp()];
        $r->session()->put(self::SESSION, $s);

        return $this->google->authUrl($s['state'], $s['verifier'], $s['nonce']);
    }

    /** GET /auth/google/callback */
    public function callback(Request $r, Accounts $accounts): RedirectResponse
    {
        $start = $r->session()->pull(self::SESSION); // once only, whatever happens next
        $user = Auth::user();
        $state = $r->query('state');
        $valid = is_array($start) && is_string($state) && hash_equals($start['state'], $state)
            && now()->getTimestamp() - $start['at'] <= self::SECONDS && $start['connect'] === $user?->id;
        if (! $valid) {
            return $user ? $this->toSecurity('expired') : $this->toLogin('expired');
        }
        $back = fn (string $reason): RedirectResponse => $start['connect'] ? $this->toSecurity($reason) : $this->toLogin($reason);
        $code = $r->query('code');
        if (! is_string($code) || $code === '') {
            return $back('cancelled');
        }

        try {
            if (! $this->google->configured()) {
                throw new SignInRefused('off');
            }
            $identity = $this->google->identify($code, $start['verifier'], $start['nonce']);
            if ($start['connect']) {
                $this->signIn->connect($user, $identity, 'settings');

                return $this->toSecurity('connected');
            }
            $person = $this->signIn->resolve($r, $identity, (bool) $start['terms']);
        } catch (SignInRefused $e) {
            if ($e->reason === 'terms') {
                return redirect('/signup?google=terms');
            }

            return $back($e->reason);
        } catch (\Throwable $e) {
            // never the message: a failed request's text can hold the code
            report(new \RuntimeException('Google sign-in failed ('.$e::class.').'));

            return $back('failed');
        }

        return $this->finish($r, $person, $accounts);
    }

    /** What the signup page shows when a new Google account is waiting for the terms. */
    public function pending(Request $r)
    {
        $i = GoogleSignIn::pendingNew($r);

        return ['google' => $i ? ['email' => $i->email, 'name' => $i->name] : null];
    }

    /** POST /api/v1/auth/google/complete — the terms ticked: create the account and sign in. */
    public function complete(Request $r, Accounts $accounts)
    {
        $r->validate(['accept_terms' => ['accepted']], ['accept_terms.accepted' => 'Please accept the Terms, Privacy Policy and Risk Disclosure to continue.']);
        try {
            $user = $this->signIn->completeNew($r);
        } catch (SignInRefused $e) {
            throw ValidationException::withMessages(['google' => $e->reason === 'password'
                ? 'An account with this email already exists. Sign in with its password once to connect Google.'
                : 'That took too long. Press Continue with Google again.']);
        }
        if ($user->status !== 'active') {
            throw ValidationException::withMessages(['google' => 'This account is suspended. Contact support.']);
        }

        return app(AuthController::class)->signIn($r, $user, $accounts, 'google');
    }

    private function finish(Request $r, User $person, Accounts $accounts): RedirectResponse
    {
        if ($person->status !== 'active') {
            return $this->toLogin('suspended');
        }
        if ($person->isStaff()) { // staff sign in at the admin path with password + authenticator, not Google
            return $this->toLogin('failed');
        }
        if (TwoFactor::enabled($person) || \App\Pipstream\Security\StaffTwoFactor::enabled($person)) { // Google replaces the password, not the second step
            AuthController::challenge($r, $person, 'google');

            return redirect('/login?step=code');
        }
        app(AuthController::class)->signIn($r, $person, $accounts, 'google');

        return redirect('/app');
    }

    private function toLogin(string $reason): RedirectResponse
    {
        return redirect('/login?'.http_build_query(['google' => $reason]));
    }

    private function toSecurity(string $reason): RedirectResponse
    {
        return redirect('/app/security?'.http_build_query(['google' => $reason]));
    }

    /** Admin → Email & sign-in (superadmin): the Google OAuth client. The secret is write-only. */
    public function adminShow()
    {
        $c = $this->google->client();

        return ['configured' => $this->google->configured(), 'source' => $c['source'], 'client_id' => $c['id'],
            'secret_hint' => $c['secret'] !== '' ? '••••'.substr($c['secret'], -4) : null, 'callback_url' => GoogleClient::callbackUrl()];
    }

    public function adminUpdate(Request $r)
    {
        $d = $r->validate(['client_id' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'], 'client_secret' => ['nullable', 'string', 'max:200'], 'clear' => ['sometimes', 'boolean']]);
        if (! empty($d['clear'])) {
            PlatformSetting::write(GoogleClient::SETTING, null);
        } else {
            $saved = PlatformSetting::read(GoogleClient::SETTING) ?? [];
            PlatformSetting::write(GoogleClient::SETTING, [
                'client_id' => trim((string) ($d['client_id'] ?? $saved['client_id'] ?? '')),
                'client_secret' => filled($d['client_secret'] ?? null) ? trim($d['client_secret']) : ($saved['client_secret'] ?? ''),
            ]);
        }
        AuditLog::record($r->user()->id, 'google_signin_settings_changed', 'platform_setting', GoogleClient::SETTING,
            ['cleared' => ! empty($d['clear']), 'secret_changed' => filled($d['client_secret'] ?? null)]);

        return $this->adminShow();
    }
}
