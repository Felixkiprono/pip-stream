<?php

namespace App\Pipstream\Security;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Authenticator-app two-step sign-in for staff (viewer, support, admin, superadmin).
 *
 * - Required: the admin console stays closed until the staff member has set up an
 *   authenticator app, and until this browser has passed a code since it signed in.
 * - The secret is encrypted with APP_KEY; recovery codes are stored only as HMACs.
 * - A code works once (totp_last_step), and 8 wrong codes in 15 minutes lock the
 *   code step for this account until the wait ends.
 * - Locked out (lost phone, no recovery codes): on the server,
 *     php artisan pipstream:staff-2fa-reset you@example.com
 *   clears it; the next visit to /admin asks to set up a new authenticator.
 */
class StaffTwoFactor
{
    /** Set in the session when this browser passed an authenticator (or recovery) code. */
    public const SESSION = 'staff_2fa_at';

    public const RECOVERY_CODES = 10;

    public const MAX_FAILS = 8;

    public static function enabled(User $u): bool
    {
        return $u->totp_confirmed_at !== null && $u->totp_secret;
    }

    /** What the admin console needs from this browser: ok | setup | verify. Null for customers. */
    public static function state(Request $r, User $u): ?string
    {
        if (! $u->isStaff()) {
            return null;
        }
        if (! self::enabled($u)) {
            return 'setup';
        }

        return $r->hasSession() && $r->session()->get(self::SESSION) ? 'ok' : 'verify';
    }

    public static function markVerified(Request $r): void
    {
        $r->session()->put(self::SESSION, now()->timestamp);
    }

    /** Start (or restart) setting up an authenticator: a new secret kept in the session until confirmed. */
    public static function begin(Request $r, User $u): array
    {
        $secret = $r->session()->get('totp_setup');
        if (! $secret || ($secret['user_id'] ?? null) !== $u->id) {
            $secret = ['user_id' => $u->id, 'secret' => Totp::secret()];
            $r->session()->put('totp_setup', $secret);
        }

        return ['secret' => $secret['secret'], 'uri' => Totp::uri($secret['secret'], $u->email)];
    }

    /** Confirm the new authenticator with its first code. Returns the recovery codes (shown once) or null. */
    public static function confirm(Request $r, User $u, #[\SensitiveParameter] string $code): ?array
    {
        $setup = $r->session()->get('totp_setup');
        if (! $setup || $setup['user_id'] !== $u->id) {
            return null;
        }
        $step = Totp::match($setup['secret'], $code);
        if ($step === null) {
            return null;
        }
        $codes = self::newRecoveryCodes();
        $u->forceFill(['totp_secret' => $setup['secret'], 'totp_confirmed_at' => now(), 'totp_last_step' => $step,
            'totp_recovery_codes' => array_map(fn ($c) => self::hash($u, $c), $codes)])->save();
        $r->session()->forget('totp_setup');
        self::markVerified($r);

        return $codes;
    }

    /**
     * An authenticator code or a recovery code. Recovery codes work once. Throws nothing: false
     * for a wrong code or while locked (see locked()).
     */
    public static function verify(User $u, #[\SensitiveParameter] string $code): bool|string
    {
        if (! self::enabled($u) || self::locked($u)) {
            return false;
        }
        $ok = false;
        $digits = preg_replace('/\D/', '', $code);
        if (strlen($digits) === Totp::DIGITS && strlen(trim($code)) <= 8) {
            $step = Totp::match($u->totp_secret, $digits, $u->totp_last_step);
            // single use, even when two requests race with the same code
            $ok = $step !== null && DB::table('users')->where('id', $u->id)
                ->where(fn ($q) => $q->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
                ->update(['totp_last_step' => $step]) === 1;
            $ok = $ok ? 'app' : false;
        } else {
            $ok = self::useRecoveryCode($u, $code) ? 'recovery' : false;
        }
        $key = self::limitKey($u);
        if ($ok) {
            RateLimiter::clear($key);
            $u->refresh();
        } else {
            RateLimiter::hit($key, 900);
        }

        return $ok;
    }

    public static function locked(User $u): bool
    {
        return RateLimiter::tooManyAttempts(self::limitKey($u), self::MAX_FAILS);
    }

    public static function lockedMinutes(User $u): int
    {
        return max(1, (int) ceil(RateLimiter::availableIn(self::limitKey($u)) / 60));
    }

    public static function recoveryLeft(User $u): int
    {
        return count($u->totp_recovery_codes ?? []);
    }

    /** New recovery codes; the old ones stop working. */
    public static function regenerateRecoveryCodes(User $u): array
    {
        $codes = self::newRecoveryCodes();
        $u->forceFill(['totp_recovery_codes' => array_map(fn ($c) => self::hash($u, $c), $codes)])->save();

        return $codes;
    }

    /** Remove the authenticator (lost phone, staff access removed). The next admin visit asks for a new one. */
    public static function clear(User $u): void
    {
        $u->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_recovery_codes' => null, 'totp_last_step' => null])->save();
        RateLimiter::clear(self::limitKey($u));
    }

    /** Admin → Team and the reset command: clear the authenticator and sign the person out everywhere. */
    public static function reset(User $u, string $actor, string $reason): void
    {
        self::clear($u);
        LoginSessions::revokeAll($u, 'two_factor_reset');
        AuditLog::record($actor, 'staff_two_factor_reset', 'user', $u->id, reason: $reason);
    }

    private static function useRecoveryCode(User $u, string $code): bool
    {
        $h = self::hash($u, $code);
        $left = $u->totp_recovery_codes ?? [];
        $i = array_search($h, $left, true);
        if ($i === false) {
            return false;
        }
        array_splice($left, $i, 1);
        $u->forceFill(['totp_recovery_codes' => $left])->save();
        AuditLog::record($u->id, 'staff_recovery_code_used', 'user', $u->id, ['left' => count($left)]);

        return true;
    }

    /** xxxxx-xxxxx, lowercase letters and digits without look-alikes. */
    private static function newRecoveryCodes(): array
    {
        $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
        $one = function () use ($abc) {
            $s = '';
            for ($i = 0; $i < 10; $i++) {
                $s .= $abc[random_int(0, strlen($abc) - 1)];
            }

            return substr($s, 0, 5).'-'.substr($s, 5);
        };

        return array_map(fn () => $one(), range(1, self::RECOVERY_CODES));
    }

    private static function hash(User $u, string $code): string
    {
        $norm = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return hash_hmac('sha256', $u->id.'|'.$norm, (string) config('app.key'));
    }

    private static function limitKey(User $u): string
    {
        return 'staff-2fa:'.$u->id;
    }
}
