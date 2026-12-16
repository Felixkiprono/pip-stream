<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Notifications\StaffInvite;
use App\Pipstream\Accounts;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\Security\StaffTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;

/**
 * Admin → Team (superadmin only): who can open the admin console, and what they can do.
 *
 *   viewer   sees every admin page except the superadmin's, changes nothing
 *   support  + answers feedback and the support inbox, pauses, pings or signs out a customer
 *   admin    + kill switch, channels, parser, tests, customer status and trials
 *   superadmin (one: PS_SUPERADMIN_EMAIL) + team, audit log, plans, insights, email, bot
 */
class TeamController extends Controller
{
    public const ROLES = ['viewer', 'support', 'admin'];

    public function index()
    {
        $staff = User::whereIn('role', User::STAFF_ROLES)->orderByRaw("case role when 'superadmin' then 0 when 'admin' then 1 when 'support' then 2 else 3 end")
            ->orderBy('created_at')->get();
        $last = DB::table('login_attempts')->whereIn('user_id', $staff->pluck('id'))->where('outcome', 'success')
            ->groupBy('user_id')->selectRaw('user_id, max(created_at) as at')->pluck('at', 'user_id');
        $inviters = User::whereIn('id', $staff->pluck('invited_by')->filter())->pluck('name', 'id');

        return ['roles' => self::ROLES, 'staff' => $staff->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role,
            'two_factor' => StaffTwoFactor::enabled($u), 'last_sign_in' => $last[$u->id] ?? null, 'last_seen' => $u->last_seen_at,
            'invited_at' => $u->invited_at, 'invited_by' => $u->invited_by ? ($inviters[$u->invited_by] ?? null) : null,
            'pending' => ! ($u->has_password ?? true) && ! isset($last[$u->id]), 'status' => $u->status,
        ])->values()];
    }

    /** Invite by email. A new address gets an account and a "choose your password" link; a customer is promoted. */
    public function store(Request $r, Accounts $accounts)
    {
        $d = $r->validate(['email' => ['required', 'email', 'max:190'], 'name' => ['nullable', 'string', 'max:80'],
            'role' => ['required', 'in:'.implode(',', self::ROLES)]]);
        $email = strtolower(trim($d['email']));
        $by = $r->user();
        $u = User::where('email', $email)->first();
        if ($u && $u->isStaff()) {
            abort(422, 'That person is already on the team. Change their role instead.');
        }
        $token = null;
        if (! $u) {
            $u = User::forceCreate(['name' => $d['name'] ?: Str::before($email, '@'), 'email' => $email, 'password' => Str::random(40),
                'has_password' => false, 'role' => $d['role'], 'invited_by' => $by->id, 'invited_at' => now()]);
            $accounts->onboard($u, quiet: true);
            $token = PasswordBroker::broker()->createToken($u);
        } else {
            $u->forceFill(['role' => $d['role'], 'invited_by' => $by->id, 'invited_at' => now()])->save();
            if (! ($u->has_password ?? true)) {
                $token = PasswordBroker::broker()->createToken($u);
            }
        }
        AuditLog::record($by->id, 'staff_invited', 'user', $u->id, ['role' => $d['role'], 'email' => $email]);
        Accounts::mailNow($u, new StaffInvite($token, $d['role'], $by->name ?: 'The PipStream superadmin'));

        return $this->index();
    }

    /** A new "choose your password" email for someone who hasn't signed in yet. */
    public function resend(Request $r, User $user)
    {
        abort_unless($user->isStaff() && ! $user->isSuperadmin(), 404);
        $token = ! ($user->has_password ?? true) ? PasswordBroker::broker()->createToken($user) : null;
        Accounts::mailNow($user, new StaffInvite($token, $user->role, $r->user()->name ?: 'The PipStream superadmin'));
        AuditLog::record($r->user()->id, 'staff_invite_resent', 'user', $user->id);

        return ['ok' => true];
    }

    public function update(Request $r, User $user)
    {
        $role = $r->validate(['role' => ['required', 'in:'.implode(',', self::ROLES)]])['role'];
        $this->guard($r, $user);
        $user->forceFill(['role' => $role])->save();
        AuditLog::record($r->user()->id, 'staff_role', 'user', $user->id, ['role' => $role]);
        Accounts::mailNow($user, new SecurityNotice('staff_role', ['role' => $role]));

        return $this->index();
    }

    /** Remove from the team: back to a customer account, authenticator removed, signed out everywhere. */
    public function destroy(Request $r, User $user)
    {
        $this->guard($r, $user);
        $user->forceFill(['role' => 'customer'])->save();
        StaffTwoFactor::clear($user);
        LoginSessions::revokeAll($user, 'staff_removed');
        AuditLog::record($r->user()->id, 'staff_removed', 'user', $user->id);
        Accounts::mailNow($user, new SecurityNotice('staff_role', ['role' => 'customer']));

        return $this->index();
    }

    /** Lost phone and recovery codes: remove their authenticator; they set up a new one on next sign-in. */
    public function resetTwoFactor(Request $r, User $user)
    {
        $reason = $r->validate(['reason' => ['required', 'string', 'min:3', 'max:300']])['reason'];
        abort_unless($user->isStaff(), 404);
        abort_if($user->id === $r->user()->id, 422, 'Replace your own authenticator from My profile.');
        StaffTwoFactor::reset($user, $r->user()->id, $reason);
        Accounts::mailNow($user, new SecurityNotice('authenticator_reset', ['by' => $r->user()->name ?: 'the superadmin']));

        return $this->index();
    }

    private function guard(Request $r, User $user): void
    {
        abort_unless($user->isStaff(), 404, 'That person is not on the team.');
        abort_if($user->id === $r->user()->id, 422, 'You cannot change your own role.');
        abort_if($user->isSuperadmin(), 422, 'The superadmin\'s role cannot be changed here.');
    }
}
