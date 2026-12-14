<?php

namespace App\Pipstream\Security\Google;

use App\Models\AuditLog;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Pipstream\Accounts;
use App\Pipstream\Legal;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\Visitors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which PipStream account a Google identity opens. An account with the same address is linked
 * straight away when Google is the authority for it (Gmail) or both Google and we have verified
 * it (provesOwner); otherwise its password is needed once. New accounts need the same explicit consent as the
 * signup form. Adapted from NanoDeploi's SocialSignIn.
 */
class GoogleSignIn
{
    /** An existing account waiting for its password before Google is linked. */
    public const PENDING_LINK = 'google.pending_link';

    /** A Google identity with no account yet, waiting for the customer to accept the terms. */
    public const PENDING_NEW = 'google.pending_new';

    private const PENDING_SECONDS = 900;

    public function __construct(private Accounts $accounts) {}

    /**
     * The account to sign in. Throws 'password' when an existing account must confirm its password
     * first, and 'terms' when a new account still needs the terms accepted (both kept in the session).
     */
    public function resolve(Request $r, Identity $identity, bool $acceptedTerms): User
    {
        if ($link = $this->link($identity)) {
            $link->update(['last_used_at' => now(), 'email' => $identity->email]);

            return $link->user;
        }
        if ($owner = User::whereRaw('lower(email) = ?', [$identity->email])->first()) {
            if ($this->provesOwner($owner, $identity)) {
                $unproven = $owner->email_verified_at === null;
                $this->connect($owner, $identity, 'email_match');
                if ($unproven) {
                    // Nobody had proved this inbox before: if someone else registered the address
                    // first, their browsers are signed out now that the real owner has shown up.
                    LoginSessions::revokeAll($owner, 'google_linked');
                }

                return $owner->fresh();
            }
            $r->session()->put(self::PENDING_LINK, ['user' => $owner->id, 'identity' => $identity->toArray(), 'at' => now()->getTimestamp()]);
            throw new SignInRefused('password');
        }
        if (! $acceptedTerms) {
            $r->session()->put(self::PENDING_NEW, ['identity' => $identity->toArray(), 'at' => now()->getTimestamp()]);
            throw new SignInRefused('terms');
        }

        return $this->create($r, $identity, 'signup');
    }

    /** The Google identity waiting for the terms, if it is less than 15 minutes old. */
    public static function pendingNew(Request $r): ?Identity
    {
        $p = $r->session()->get(self::PENDING_NEW);

        return is_array($p) && now()->getTimestamp() - $p['at'] <= self::PENDING_SECONDS ? Identity::from($p['identity']) : null;
    }

    /** Finishes a new account once the terms are ticked. */
    public function completeNew(Request $r): User
    {
        $identity = self::pendingNew($r) ?? throw new SignInRefused('expired');
        $r->session()->forget(self::PENDING_NEW);
        if ($link = $this->link($identity)) {
            return $link->user;
        }
        if (User::whereRaw('lower(email) = ?', [$identity->email])->exists()) {
            throw new SignInRefused('password'); // someone registered that address in the meantime
        }

        return $this->create($r, $identity, 'update');
    }

    /**
     * When Google's word is enough to open an existing account with the same address:
     * - a Gmail address: Google runs Gmail, so it is the authority on who owns it;
     * - any other address Google has verified, when the account owner also proved it to us
     *   (a reset link or a code), so both sides have checked the same inbox.
     * Otherwise (e.g. a company address never verified with us) the password is needed once.
     */
    private function provesOwner(User $owner, Identity $identity): bool
    {
        return preg_match('/@(gmail|googlemail)\.com$/D', $identity->email) === 1 || $owner->email_verified_at !== null;
    }

    /** Called after every full sign-in with a password: links what was waiting for it. */
    public function finishPending(Request $r, User $user): void
    {
        $p = $r->session()->pull(self::PENDING_LINK);
        if (! is_array($p) || $p['user'] !== $user->id || now()->getTimestamp() - $p['at'] > self::PENDING_SECONDS) {
            return;
        }
        try { // signing in must work even if linking does not
            $this->connect($user, Identity::from($p['identity']), 'after_password');
        } catch (SignInRefused) {
        }
    }

    public function connect(User $user, Identity $identity, string $how): void
    {
        $link = $this->link($identity);
        if ($link && $link->user_id !== $user->id) {
            throw new SignInRefused('taken');
        }
        $mine = $user->socialAccounts()->where('provider', 'google')->first();
        if ($mine && $mine->provider_id !== $identity->id) {
            throw new SignInRefused('another');
        }
        if ($link) {
            return;
        }
        try {
            $this->store($user, $identity);
        } catch (UniqueConstraintViolationException) {
            throw new SignInRefused('taken');
        }
        if ($identity->email === mb_strtolower($user->email) && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save(); // Google has verified it
        }
        AuditLog::record($user->id, 'google_linked', 'user', $user->id, ['how' => $how, 'google_email' => $identity->email]);
        self::tell($user, true, $identity->email);
    }

    /** Only when the account can still sign in another way. */
    public function disconnect(User $user): void
    {
        if (! $user->fresh()->has_password) {
            throw new SignInRefused('no_password');
        }
        $link = $user->socialAccounts()->where('provider', 'google')->first();
        if ($link) {
            $link->delete();
            AuditLog::record($user->id, 'google_unlinked', 'user', $user->id, ['google_email' => $link->email]);
            self::tell($user, false, (string) $link->email);
        }
    }

    /** A stolen session must not be able to add or remove a way in unnoticed. */
    public static function tell(User $user, bool $added, string $googleEmail): void
    {
        Accounts::safely(fn () => $user->notify(new SecurityNotice($added ? 'google_linked' : 'google_unlinked', ['google_email' => $googleEmail])));
    }

    private function create(Request $r, Identity $identity, string $via): User
    {
        try {
            $user = DB::transaction(function () use ($identity): User {
                $user = User::create(['name' => $identity->name, 'email' => $identity->email, 'password' => Str::password(64), 'role' => 'customer']);
                $user->forceFill(['email_verified_at' => now(), 'has_password' => false])->save();
                $this->store($user, $identity);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // the same sign-in finished twice at once: the first one made the account
            return $this->link($identity)?->user ?? throw new SignInRefused('failed');
        }
        Legal::record($user, Legal::REQUIRED, $r->ip(), 'signup');
        $this->accounts->onboard($user);
        Visitors::claim($r, $user->id);
        AuditLog::record($user->id, 'google_linked', 'user', $user->id, ['how' => 'new_account', 'via' => $via]);

        return $user->fresh();
    }

    private function store(User $user, Identity $identity): void
    {
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => $identity->id, 'email' => $identity->email, 'last_used_at' => now()]);
    }

    private function link(Identity $identity): ?SocialAccount
    {
        return SocialAccount::where(['provider' => 'google', 'provider_id' => $identity->id])->first();
    }
}
