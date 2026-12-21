<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on every page and API answer, whatever web server is in front
 * (docker/nginx sets some of these; NanoDeploi's own nginx does not). HSTS only over HTTPS in
 * production, so local http development keeps working.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $res = $next($request);
        $h = $res->headers;
        foreach (['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'X-Frame-Options' => 'DENY'] as $k => $v) {
            if (! $h->has($k)) {
                $h->set($k, $v);
            }
        }
        if ($request->isSecure() && app()->environment('production') && ! $h->has('Strict-Transport-Security')) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $res;
    }
}
