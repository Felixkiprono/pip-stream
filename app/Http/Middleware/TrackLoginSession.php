<?php

namespace App\Http\Middleware;

use App\Pipstream\Security\LoginSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a browser's sign-in when its login_sessions row was ended elsewhere (Settings → Security,
 * "It wasn't me", a password change). Sessions from before this existed, or restored from a
 * "remember me" cookie, get a row on their first request so they show up and can be ended too.
 */
class TrackLoginSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }
        $u = Auth::guard('web')->user();
        $key = $request->session()->get(LoginSessions::KEY);
        $row = LoginSessions::current($request);
        if ($row && $row->user_id !== $u->id) { // another account was signed in on this browser without start(): track it afresh
            $row = null;
        }
        $ended = $row && $row->ended_at !== null;
        // a ps_sid whose row is gone was ended and pruned; a session with no ps_sid at all predates the
        // rows and must not outlive "It wasn't me" / "Sign out everywhere" (a valid remember-me cookie is
        // a fresh sign-in, because ending every session rotates remember_token)
        $orphan = ! $row && (($key && ! DB::table('login_sessions')->where('session_key', hash('sha256', $key))->exists())
            || (! $key && $u->sessions_revoked_at && ! Auth::guard('web')->viaRemember()));
        if ($ended || $orphan) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(401, 'You were signed out of this device.');
        }
        if (! $row) {
            LoginSessions::start($request, $u, Auth::guard('web')->viaRemember() ? 'remembered' : 'existing');
        } elseif (now()->diffInSeconds($row->last_seen_at, true) > 300) {
            DB::table('login_sessions')->where('id', $row->id)->update(['last_seen_at' => now(), 'ip' => $request->ip()]);
        }

        return $next($request);
    }
}
