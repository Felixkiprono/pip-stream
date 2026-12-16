<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** `role:admin` on an admin route: at least that staff role (viewer < support < admin < superadmin). */
class EnsureStaffRole
{
    public function handle(Request $request, Closure $next, string $min = 'admin')
    {
        abort_unless($request->user()?->hasStaffRole($min), 403, 'Your role doesn\'t allow this. Ask the superadmin.');

        return $next($request);
    }
}
