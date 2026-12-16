<?php

namespace App\Models;

use App\Pipstream\Visitors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit trail (a database trigger refuses UPDATE and DELETE and chains each row's
 * hash to the previous one). Who did what, to which customer, with what outcome, from where.
 *
 * Secrets never go in: detail keys that look like credentials are replaced with "[redacted]"
 * before the row is written (see self::redact).
 */
class AuditLog extends Model
{
    protected $table = 'audit_log';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['detail' => 'array', 'at' => 'datetime'];

    /** Keys whose values are never stored, at any depth. */
    private const SECRET = '/pass(word)?|secret|token|api[_-]?key|otp|code_hash|^code$|cipher|session|cookie|credential|private|authorization|signature|hash/i';

    /**
     * @param  string  $actor  a user id (usr_...), or a system actor such as 'laravel', 'watchdog', 'paystack'
     * @param  'success'|'failure'|'denied'|'partial'  $outcome
     * @param  string|null  $subject  the customer affected; defaults to the user entity, or the acting customer
     */
    public static function record(string $actor, string $action, ?string $entity = null, ?string $entityId = null, array $detail = [],
        string $outcome = 'success', ?string $reason = null, ?string $subject = null): void
    {
        [$type, $role] = self::actorType($actor);
        $req = app()->bound('request') && request()->route() ? request() : null; // an HTTP request, not artisan or a queue job
        $subject ??= $entity === 'user' ? $entityId : ($type === 'customer' ? $actor : null);
        $ua = $req?->userAgent();
        static::query()->insert([
            'actor' => $actor, 'action' => $action, 'entity' => $entity, 'entity_id' => $entityId,
            'detail' => json_encode((object) self::redact($detail)),
            'actor_type' => $type, 'actor_role' => $role, 'outcome' => $outcome, 'reason' => $reason ? mb_substr($reason, 0, 500) : null,
            'subject_user_id' => $subject, 'ip' => $req?->ip(),
            'user_agent' => $ua ? implode(' · ', Visitors::agent($ua)) : null,
            'request_id' => Context::get('request_id'),
        ]);
    }

    /** customer | admin | support | system | service, and the role at the time of the action. */
    public static function actorType(string $actor): array
    {
        if (str_starts_with($actor, 'usr_')) {
            $role = DB::table('users')->where('id', $actor)->value('role');

            return [match ($role) {
                'superadmin', 'admin', 'support', 'viewer' => 'admin',
                'customer' => 'customer',
                default => 'user',
            }, $role];
        }

        return [in_array($actor, ['paystack', 'paddle', 'polar', 'telegram', 'engine'], true) ? 'service' : 'system', null];
    }

    public static function redact(array $detail): array
    {
        foreach ($detail as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET, $k)) {
                $detail[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $detail[$k] = self::redact($v);
            }
        }

        return $detail;
    }
}
