<?php

namespace App\Pipstream;

/**
 * The admin console lives at a hidden path (PS_ADMIN_PATH), not /admin. Its web pages, its
 * sign-in page and its API (/api/v1/<path>/...) all use it; /admin and /superadmin answer 404.
 *
 * This is obscurity on top of the real controls (staff roles, password, authenticator code),
 * not instead of them: it keeps scanners and curious visitors off the admin sign-in page.
 */
class AdminPath
{
    public const RESERVED = ['admin', 'superadmin', 'app', 'api', 'login', 'signup', 'start', 'ea', 'webhooks', 'auth', 'up'];

    /** The path segment, without slashes. */
    public static function segment(): string
    {
        $set = strtolower(trim((string) config('pipstream.admin_path'), "/ \t"));
        if (preg_match('/^[a-z0-9][a-z0-9-]{15,63}$/', $set) && ! in_array($set, self::RESERVED, true)) {
            return $set;
        }

        // not set (or too short to be hidden): stable per server, unguessable without APP_KEY
        return 'ops-'.substr(hash_hmac('sha256', 'pipstream-admin-path', (string) config('app.key')), 0, 20);
    }

    /** True when PS_ADMIN_PATH is set to a usable value (not the derived fallback). */
    public static function configured(): bool
    {
        return self::segment() === strtolower(trim((string) config('pipstream.admin_path'), "/ \t"));
    }

    /** /<segment>/<sub> on this site. */
    public static function path(string $sub = ''): string
    {
        return '/'.self::segment().($sub !== '' ? '/'.ltrim($sub, '/') : '');
    }

    /** Full https:// link (emails, bot buttons). */
    public static function url(string $sub = ''): string
    {
        return PublicUrl::to(self::path($sub));
    }
}
