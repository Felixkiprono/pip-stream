<?php

namespace App\Pipstream\Security;

use App\Models\User;
use App\Notifications\SecurityCode;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Email one-time codes (the second step of sign-in, and confirming 2FA changes).
 *
 * Policy:
 * - 6 digits from random_int (CSPRNG), valid for CODE_MINUTES, single use.
 * - Only HMAC-SHA256(APP_KEY, id|code) is stored; the code itself is never logged or stored.
 * - Asking for a new code invalidates every earlier unused code for the same purpose.
 * - At most one new code per RESEND_SECONDS and MAX_PER_HOUR per account and purpose.
 * - MAX_ATTEMPTS wrong tries burn the code; a new one has to be requested.
 *
 * Email codes protect against a stolen or guessed password. They are weaker than an
 * authenticator app or a passkey (whoever controls the inbox controls the code), which are
 * the planned next step.
 */
class TwoFactor
{
    public const CODE_MINUTES = 10;

    public const RESEND_SECONDS = 60;

    public const MAX_PER_HOUR = 5;

    public const MAX_ATTEMPTS = 5;

    public static function enabled(User $u): bool
    {
        return $u->two_factor_email_at !== null;
    }

    /** Email a fresh code. Throws a validation error (field `code`) when asked too often. */
    public static function issue(User $u, string $purpose, ?string $ip = null): string
    {
        $recent = DB::table('two_factor_codes')->where('user_id', $u->id)->where('purpose', $purpose)
            ->where('created_at', '>=', now()->subHour())->orderByDesc('created_at')->get(['created_at']);
        if ($recent->isNotEmpty() && now()->diffInSeconds($recent->first()->created_at, true) < self::RESEND_SECONDS) {
            throw ValidationException::withMessages(['code' => 'We just sent a code. Wait a minute before asking for another.']);
        }
        if ($recent->count() >= self::MAX_PER_HOUR) {
            throw ValidationException::withMessages(['code' => 'Too many codes asked for. Try again in an hour, or contact support.']);
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $id = Ids::new('tfc');
        DB::transaction(function () use ($u, $purpose, $id, $code, $ip) {
            DB::table('two_factor_codes')->where('user_id', $u->id)->where('purpose', $purpose)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            DB::table('two_factor_codes')->insert(['id' => $id, 'user_id' => $u->id, 'purpose' => $purpose,
                'code_hash' => self::hash($id, $code), 'ip' => $ip, 'expires_at' => now()->addMinutes(self::CODE_MINUTES), 'created_at' => now()]);
        });
        Accounts::mailNow($u, new SecurityCode($code, $purpose, self::CODE_MINUTES));

        return $id;
    }

    /** True once for the right, unexpired, latest code. */
    public static function verify(User $u, string $purpose, #[\SensitiveParameter] string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        $row = DB::table('two_factor_codes')->where('user_id', $u->id)->where('purpose', $purpose)->whereNull('consumed_at')
            ->where('expires_at', '>', now())->orderByDesc('created_at')->first();
        if (! $row || strlen($code) !== 6) {
            return false;
        }
        $tries = DB::table('two_factor_codes')->where('id', $row->id)->whereNull('consumed_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)->increment('attempts');
        if (! $tries) {
            return false;
        }
        if (! hash_equals($row->code_hash, self::hash($row->id, $code))) {
            if ($row->attempts + 1 >= self::MAX_ATTEMPTS) {
                DB::table('two_factor_codes')->where('id', $row->id)->update(['consumed_at' => now()]);
            }

            return false;
        }

        // single use, even if two requests race with the same code
        return DB::table('two_factor_codes')->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => now()]) === 1;
    }

    private static function hash(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.'|'.$code, (string) config('app.key'));
    }

    /** a••••@example.com: enough to know which inbox to check, not enough to learn the address. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'••••@'.$domain;
    }
}
