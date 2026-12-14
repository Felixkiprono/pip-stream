<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request id on every request: in the X-Request-Id response header, in every log line
 * (Laravel Context) and on audit rows written during the request, so support can follow one
 * action across the app, the logs and the audit log. An incoming id is kept only if it looks safe.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $in = (string) $request->headers->get('X-Request-Id');
        $id = preg_match('/^[A-Za-z0-9._-]{8,64}$/', $in) ? $in : 'req_'.strtolower((string) Str::ulid());
        Context::add('request_id', $id);
        $res = $next($request);
        $res->headers->set('X-Request-Id', $id);

        return $res;
    }
}
