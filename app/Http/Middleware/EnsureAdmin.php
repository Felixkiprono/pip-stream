<?php

namespace App\Http\Middleware;

use App\Pipstream\Security\StaffTwoFactor;
use Closure;
use Illuminate\Http\Request;

/**
 * Server-side guard for /api/v1/admin: hiding screens in React is not access control.
 *
 * - Staff only (viewer, support, admin, superadmin).
 * - Authenticator two-step sign-in is required: until it is set up, and until this browser has
 *   passed a code, every admin API answers 403 with `two_factor` = setup | verify.
 * - Viewers are read-only: anything but GET is refused. Routes that need more than support
 *   carry `role:admin` (EnsureStaffRole).
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $u = $request->user();
        abort_unless($u?->isStaff(), 404); // customers: as if nothing were here
        $state = StaffTwoFactor::state($request, $u);
        if ($state !== 'ok') {
            return response()->json(['message' => $state === 'setup'
                ? 'Set up an authenticator app to open the admin console.'
                : 'Enter the code from your authenticator app to open the admin console.', 'two_factor' => $state], 403);
        }
        if (! $request->isMethodSafe() && ! $u->hasStaffRole('support') && ! $request->is('api/v1/admin/parse-preview')) { // the parser lab only reads
            abort(403, 'Your role can view the admin console but not change anything.');
        }

        return $next($request);
    }
}
