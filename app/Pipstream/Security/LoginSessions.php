<?php

namespace App\Pipstream\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use App\Pipstream\Visitors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signed-in browsers and sign-in history.
 *
 * Each signed-in session carries a random `ps_sid` that points at a login_sessions row. Ending
 * the row (logout, "sign out this device", password change, "It wasn't me") signs that browser
 * out on its next request, whatever SESSION_DRIVER stores the session in. Ending every session
 * also rotates remember_token so a "remember me" cookie can't sign the browser back in.
 *
 * No passwords, codes or tokens are stored here: IP, approximate place from the IP, and a
 * coarse device/browser/OS read from the user agent.
 */
class LoginSessions
{
    public const KEY = 'ps_sid';

    /** Start tracking the session that was just signed in (call after session()->regenerate()). */
    public static function start(Request $r, User $u, string $how = 'password'): string
    {
        $id = Ids::new('lses');
        $key = Str::random(48);
        $who = self::who($r);
        DB::table('login_sessions')->insert(['id' => $id, 'user_id' => $u->id, 'session_key' => hash('sha256', $key), 'how' => $how,
            'created_at' => now(), 'last_seen_at' => now()] + $who);
        $r->session()->put(self::KEY, $key);
        Visitors::staffSignedIn($r, $u); // a staff browser stops counting as a landing-page visitor
        if (in_array($how, ['password', 'two_factor', 'reset', 'google', 'google_two_factor'], true)) {
            self::attempt($r, $u, 'success', $id, $who);
            self::afterResponse(fn () => self::locate($id, $u));
        }

        return $id;
    }

    /** One row in the sign-in history. Only for accounts that exist (nothing is stored for unknown emails). */
    public static function attempt(Request $r, User $u, string $outcome, ?string $sessionId = null, ?array $who = null): void
    {
        $who ??= self::who($r);
        DB::table('login_attempts')->insert(['user_id' => $u->id, 'outcome' => $outcome, 'login_session_id' => $sessionId, 'created_at' => now()] + $who);
        if ($u->isAdmin()) { // staff sign-ins and failures belong in the admin audit log too
            AuditLog::record($u->id, 'staff_sign_in_'.$outcome, 'user', $u->id, ['ip' => $who['ip']],
                outcome: $outcome === 'success' ? 'success' : ($outcome === 'challenged' ? 'partial' : 'failure'));
        }
    }

    /** The login_sessions row for this request's session, or null. */
    public static function current(Request $r): ?object
    {
        $key = $r->hasSession() ? $r->session()->get(self::KEY) : null;

        return $key ? DB::table('login_sessions')->where('session_key', hash('sha256', $key))->first() : null;
    }

    public static function end(Request $r, string $reason = 'logout'): void
    {
        if ($row = self::current($r)) {
            DB::table('login_sessions')->where('id', $row->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => $reason]);
        }
    }

    /** End one of the customer's own sessions. False when it isn't theirs or already ended. */
    public static function revoke(User $u, string $id, string $reason = 'revoked'): bool
    {
        return DB::table('login_sessions')->where('id', $id)->where('user_id', $u->id)->whereNull('ended_at')
            ->update(['ended_at' => now(), 'end_reason' => $reason]) === 1;
    }

    /** End every session except $keepId (null: all of them) and invalidate remember-me cookies. */
    public static function revokeAll(User $u, string $reason, ?string $keepId = null): int
    {
        $n = DB::table('login_sessions')->where('user_id', $u->id)->whereNull('ended_at')
            ->when($keepId, fn ($q) => $q->where('id', '<>', $keepId))->update(['ended_at' => now(), 'end_reason' => $reason]);
        // database session driver: remove the rows too (Redis sessions end through the check above)
        DB::table('sessions')->where('user_id', $u->id)->delete();
        // sessions from before login_sessions rows existed carry no ps_sid: TrackLoginSession signs those out too
        $u->forceFill(['remember_token' => Str::random(60), 'sessions_revoked_at' => now()])->save();

        return $n;
    }

    /** Close sessions that haven't been used for longer than the session lifetime. */
    public static function expireIdle(): int
    {
        return DB::table('login_sessions')->whereNull('ended_at')
            ->where('last_seen_at', '<', now()->subMinutes((int) config('session.lifetime', 120)))
            ->update(['ended_at' => now(), 'end_reason' => 'expired']);
    }

    /** Coarse request details: IP, device type, browser and OS family. Never the full user agent. */
    public static function who(Request $r): array
    {
        [$device, $browser, $os] = Visitors::agent((string) $r->userAgent());
        $cc = strtoupper((string) $r->header('CF-IPCountry'));

        return ['ip' => $r->ip(), 'device' => $device, 'browser' => $browser, 'os' => $os,
            'country' => preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'XX' ? $cc : null];
    }

    /** Fill the approximate place after the response, then tell the owner if this device or country is new to the account. */
    public static function locate(string $sessionId, User $u): void
    {
        $s = DB::table('login_sessions')->find($sessionId);
        if (! $s) {
            return;
        }
        $geo = $s->ip ? Visitors::geo($s->ip) : null;
        if ($geo) {
            $set = array_filter(['country' => $s->country ?: ($geo['country'] ?? null), 'region' => $geo['region'] ?? null, 'city' => $geo['city'] ?? null]);
            DB::table('login_sessions')->where('id', $sessionId)->update($set);
            DB::table('login_attempts')->where('login_session_id', $sessionId)->update($set);
            $s = DB::table('login_sessions')->find($sessionId);
        }
        $seen = DB::table('login_sessions')->where('user_id', $u->id)->where('id', '<>', $sessionId)
            ->where('created_at', '>=', now()->subDays(90))->whereIn('how', ['password', 'two_factor', 'reset', 'existing', 'google', 'google_two_factor'])
            ->get(['browser', 'os', 'country']);
        $first = $seen->isEmpty();
        $knownDevice = $seen->contains(fn ($x) => $x->browser === $s->browser && $x->os === $s->os);
        $knownCountry = ! $s->country || $seen->contains(fn ($x) => $x->country === $s->country);
        if (! $first && (! $knownDevice || ! $knownCountry)) {
            Accounts::mailNow($u, new SecurityNotice('new_sign_in', ['browser' => $s->browser, 'os' => $s->os, 'ip' => $s->ip,
                'place' => implode(', ', array_filter([$s->city, $s->region, $s->country]))]));
        }
    }

    /** What the customer (or an authorised admin) sees. */
    public static function present(object $s, ?string $currentId = null): array
    {
        return ['id' => $s->id, 'current' => $s->id === $currentId, 'ip' => $s->ip, 'device' => $s->device, 'browser' => $s->browser, 'os' => $s->os,
            'place' => implode(', ', array_filter([$s->city ?? null, $s->region ?? null, $s->country ?? null])) ?: null,
            'how' => $s->how ?? null, 'created_at' => $s->created_at, 'last_seen_at' => $s->last_seen_at ?? null,
            'ended_at' => $s->ended_at ?? null, 'end_reason' => $s->end_reason ?? null];
    }

    public static function history(User $u, int $limit = 50): array
    {
        return DB::table('login_attempts')->where('user_id', $u->id)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
            ->get()->map(fn ($a) => ['outcome' => $a->outcome, 'at' => $a->created_at, 'ip' => $a->ip, 'device' => $a->device,
                'browser' => $a->browser, 'os' => $a->os,
                'place' => implode(', ', array_filter([$a->city, $a->region, $a->country])) ?: null])->all();
    }

    public static function active(User $u, ?string $currentId = null): array
    {
        return DB::table('login_sessions')->where('user_id', $u->id)->whereNull('ended_at')->orderByDesc('last_seen_at')->limit(50)
            ->get()->map(fn ($s) => self::present($s, $currentId))->all();
    }

    private static function afterResponse(callable $fn): void
    {
        $safe = fn () => Accounts::safely($fn);
        app()->runningInConsole() ? $safe() : \Illuminate\Support\defer($safe);
    }
}
