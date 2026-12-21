<?php

namespace App\Pipstream\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Notifications\VerifyEmail;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use App\Pipstream\PublicUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Email links that prove a customer owns an address:
 * - verify: sent after sign-up (and on "Resend"); marks the account's email as confirmed.
 * - change: sent to the NEW address when a customer changes their email; the change only happens
 *   when they open it, and the old address is told.
 *
 * Tokens are 40 random characters; only their SHA-256 is stored. A link works once, expires after
 * HOURS, and asking for a new one cancels the earlier ones of the same purpose.
 */
final class EmailLinks
{
    public const HOURS = 24;

    public const RESEND_SECONDS = 60;

    public static function sendVerify(User $u): void
    {
        if ($u->email_verified_at !== null) {
            return;
        }
        self::send($u, 'verify', $u->email);
    }

    public static function sendChange(User $u, string $newEmail): void
    {
        self::send($u, 'change', $newEmail);
    }

    private static function send(User $u, string $purpose, string $email): void
    {
        $last = DB::table('email_verifications')->where('user_id', $u->id)->where('purpose', $purpose)->max('created_at');
        if ($last && now()->diffInSeconds($last, true) < self::RESEND_SECONDS) {
            throw ValidationException::withMessages(['email' => 'We just sent a link. Wait a minute before asking for another.']);
        }
        $token = Str::random(40);
        DB::transaction(function () use ($u, $purpose, $email, $token) {
            DB::table('email_verifications')->where('user_id', $u->id)->where('purpose', $purpose)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            DB::table('email_verifications')->insert(['id' => Ids::new('emv'), 'user_id' => $u->id, 'purpose' => $purpose,
                'email' => $email, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(self::HOURS), 'created_at' => now()]);
        });
        $mail = new VerifyEmail(PublicUrl::to('/verify-email', ['token' => $token]), $purpose, self::HOURS);
        if ($purpose === 'verify') {
            Accounts::mailNow($u, $mail);
        } else {
            Accounts::mailNow(Notification::route('mail', $email), $mail);
        }
    }

    /**
     * Use a link. Returns ['purpose' => ..., 'email' => ...] or throws a validation error (field `token`).
     */
    public static function confirm(#[\SensitiveParameter] string $token): array
    {
        $row = DB::table('email_verifications')->where('token_hash', hash('sha256', $token))->first();
        if (! $row || $row->consumed_at !== null || now()->greaterThan($row->expires_at)) {
            throw ValidationException::withMessages(['token' => 'This link has expired or was already used. Ask for a new one in Settings.']);
        }
        $u = User::find($row->user_id);
        if (! $u) {
            throw ValidationException::withMessages(['token' => 'This link has expired or was already used.']);
        }
        if (DB::table('email_verifications')->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => now()]) !== 1) {
            throw ValidationException::withMessages(['token' => 'This link was already used.']);
        }
        if ($row->purpose === 'verify') {
            if (mb_strtolower($u->email) === mb_strtolower($row->email) && $u->email_verified_at === null) {
                $u->forceFill(['email_verified_at' => now()])->save();
                AuditLog::record($u->id, 'email_verified', 'user', $u->id);
            }

            return ['purpose' => 'verify', 'email' => $u->email];
        }
        $new = mb_strtolower($row->email);
        if (User::whereRaw('lower(email) = ?', [$new])->where('id', '<>', $u->id)->exists()) {
            throw ValidationException::withMessages(['token' => 'That email is already used by another PipStream account.']);
        }
        $old = $u->email;
        $u->forceFill(['email' => $new, 'email_verified_at' => now()])->save();
        AuditLog::record($u->id, 'email_changed', 'user', $u->id, ['from' => $old, 'to' => $new]);
        // the old address hears about it, in case it wasn't them
        Accounts::mailNow(Notification::route('mail', $old), new SecurityNotice('email_changed', ['email' => $new]));

        return ['purpose' => 'change', 'email' => $new];
    }
}
