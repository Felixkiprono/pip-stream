<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Pipstream\AuditChain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Audit log (superadmin only). Search and filter, one event in detail, CSV/JSON export
 * of the filtered rows, and a chain check. Viewing an event and exporting are recorded too.
 * Nothing here can change or delete a row (the database refuses it anyway).
 */
class AuditController extends Controller
{
    private const COLUMNS = ['seq', 'uid', 'at', 'actor', 'actor_type', 'actor_role', 'action', 'outcome', 'entity', 'entity_id',
        'subject_user_id', 'reason', 'ip', 'user_agent', 'request_id', 'detail'];

    public const CATEGORIES = [
        'security' => ['password_%', 'two_factor_%', 'session%', 'signed_out_everywhere', 'staff_sign_in_%', 'admin_two_factor_reset', 'admin_sessions_revoked', 'email_%', 'staff_email_changed'],
        'customer' => ['user_%', 'founding_member', 'lifetime_granted', 'trial_extended', 'legal_accepted'],
        'billing' => ['payment_%', 'lifetime_granted', 'trial_extended', 'billing_%'],
        'integrations' => ['broker_%', 'ea_key_rotated', 'channel_%', 'telegram_%', 'bot_%', 'live_confirm'],
        'trading' => ['kill_switch_%', 'rule_%', 'close_all_requested', 'admin_ea_ping', 'channel_test%'],
        'platform' => ['mail_%', 'bot_settings_changed', 'bot_webhook_set', 'parser_profile_updated', 'channel_updated', 'bot_broadcast', 'inbox_message'],
        'data_access' => ['admin_viewed_%', 'member_%', 'audit_%', 'history_export%', 'history_replayed'],
    ];

    public function index(Request $r)
    {
        $q = $this->filtered($r);
        $per = 50;
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('seq')->offset(($page - 1) * $per)->limit($per)->get(self::COLUMNS);
        $names = DB::table('users')->whereIn('id', $rows->pluck('actor')->merge($rows->pluck('subject_user_id'))->filter()->unique())
            ->pluck('email', 'id');

        return ['entries' => $rows->map(fn ($e) => $this->present($e, $names)), 'total' => $total, 'page' => $page, 'per_page' => $per,
            'categories' => array_keys(self::CATEGORIES)];
    }

    public function show(Request $r, string $uid)
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/', $uid), 404);
        $e = AuditLog::where('uid', $uid)->first(self::COLUMNS);
        abort_unless($e, 404);
        AuditLog::record($r->user()->id, 'audit_event_viewed', 'audit_log', $uid);
        $names = DB::table('users')->whereIn('id', array_filter([$e->actor, $e->subject_user_id]))->pluck('email', 'id');
        $related = $e->request_id ? AuditLog::where('request_id', $e->request_id)->where('uid', '<>', $uid)->orderBy('seq')->limit(20)
            ->get(['uid', 'at', 'action', 'outcome']) : collect();

        return ['entry' => $this->present($e, $names) + ['hash' => DB::table('audit_log')->where('uid', $uid)->value('hash')], 'related' => $related];
    }

    /** CSV or JSON of the current filters, at most 10,000 rows, streamed (no file is stored). */
    public function export(Request $r)
    {
        $format = $r->query('format') === 'json' ? 'json' : 'csv';
        $q = $this->filtered($r)->orderBy('seq')->limit(10000);
        $count = (clone $q)->count();
        AuditLog::record($r->user()->id, 'audit_exported', 'audit_log', null,
            ['format' => $format, 'rows' => $count, 'filters' => $r->only(['q', 'actor', 'actor_type', 'outcome', 'category', 'from', 'to', 'subject'])]);
        $name = 'pipstream-audit-'.now()->utc()->format('Ymd-His').'.'.$format;
        $headers = ['Content-Type' => $format === 'json' ? 'application/json' : 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store',
            'Content-Disposition' => "attachment; filename=\"{$name}\""];

        return response()->stream(function () use ($q, $format) {
            $out = fopen('php://output', 'w');
            if ($format === 'csv') {
                fputcsv($out, ['generated_at_utc', now()->utc()->toIso8601String()]);
                fputcsv($out, self::COLUMNS);
            } else {
                fwrite($out, '{"generated_at_utc":"'.now()->utc()->toIso8601String().'","timezone":"UTC","entries":[');
            }
            $first = true;
            foreach ($q->cursor() as $e) {
                $row = $e->only(self::COLUMNS);
                $row['at'] = $e->at?->utc()->format('Y-m-d\TH:i:s.u\Z');
                if ($format === 'csv') {
                    $row['detail'] = json_encode($row['detail']);
                    fputcsv($out, array_map(fn ($v) => self::csvSafe($v), array_values($row)));
                } else {
                    fwrite($out, ($first ? '' : ',').json_encode($row));
                }
                $first = false;
            }
            if ($format === 'json') {
                fwrite($out, ']}');
            }
            fclose($out);
        }, 200, $headers);
    }

    public function verify(Request $r)
    {
        $res = AuditChain::verify();
        AuditLog::record($r->user()->id, 'audit_chain_verified', 'audit_log', null, ['ok' => $res['ok'], 'rows' => $res['rows']],
            outcome: $res['ok'] ? 'success' : 'failure');

        return $res;
    }

    private function filtered(Request $r): Builder
    {
        $d = $r->validate([
            'q' => ['nullable', 'string', 'max:120'], 'actor' => ['nullable', 'string', 'max:120'], 'subject' => ['nullable', 'string', 'max:120'],
            'actor_type' => ['nullable', 'in:customer,admin,user,system,service'], 'outcome' => ['nullable', 'in:success,failure,denied,partial'],
            'category' => ['nullable', 'in:'.implode(',', array_keys(self::CATEGORIES))], 'action' => ['nullable', 'string', 'max:80'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'entity' => ['nullable', 'string', 'max:40'],
        ]);
        $q = AuditLog::query();
        $user = fn (string $s) => str_contains($s, '@') ? (DB::table('users')->where('email', strtolower($s))->value('id') ?? '-') : $s;
        if ($s = trim($d['q'] ?? '')) { // event id, request id, resource id, or a customer's email/id
            $id = $user($s);
            $q->where(fn ($w) => $w->where('entity_id', $s)->orWhere('request_id', $s)->orWhere('actor', $id)->orWhere('subject_user_id', $id)
                ->when(preg_match('/^[0-9a-f-]{36}$/', $s), fn ($w) => $w->orWhere('uid', $s))
                ->orWhere('action', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $s).'%'));
        }
        if (! empty($d['actor'])) {
            $q->where('actor', $user($d['actor']));
        }
        if (! empty($d['subject'])) {
            $q->where('subject_user_id', $user($d['subject']));
        }
        foreach (['actor_type', 'outcome', 'entity', 'action'] as $f) {
            if (! empty($d[$f])) {
                $q->where($f, $d[$f]);
            }
        }
        if (! empty($d['category'])) {
            $q->where(fn ($w) => array_map(fn ($p) => $w->orWhere('action', 'like', $p), self::CATEGORIES[$d['category']]));
        }
        if (! empty($d['from'])) {
            $q->where('at', '>=', \Illuminate\Support\Carbon::parse($d['from'])->utc());
        }
        if (! empty($d['to'])) {
            $q->where('at', '<', \Illuminate\Support\Carbon::parse($d['to'])->utc()->addDay()->startOfDay());
        }

        return $q;
    }

    private function present(AuditLog $e, $names): array
    {
        return ['uid' => $e->uid, 'seq' => $e->seq, 'at' => $e->at?->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'actor' => $e->actor, 'actor_email' => $names[$e->actor] ?? null, 'actor_type' => $e->actor_type, 'actor_role' => $e->actor_role,
            'action' => $e->action, 'outcome' => $e->outcome, 'entity' => $e->entity, 'entity_id' => $e->entity_id,
            'subject_user_id' => $e->subject_user_id, 'subject_email' => $names[$e->subject_user_id] ?? null,
            'reason' => $e->reason, 'ip' => $e->ip, 'user_agent' => $e->user_agent, 'request_id' => $e->request_id,
            'detail' => AuditLog::redact((array) $e->detail)];
    }

    /** Spreadsheet formula injection: a cell starting with = + - @ is prefixed so Excel shows it as text. */
    public static function csvSafe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }
}
