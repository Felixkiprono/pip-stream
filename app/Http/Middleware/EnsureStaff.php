<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Staff, before the two-step check: setting up or entering the authenticator code. */
class EnsureStaff
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->isStaff(), 404);

        return $next($request);
    }
}
