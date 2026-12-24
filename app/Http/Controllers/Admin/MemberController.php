<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Pipstream\MemberActivity;
use App\Pipstream\Trading;
use Illuminate\Http\Request;

/**
 * Admin → Member activity (superadmin only): what each customer has been doing. Opening one
 * member's report and downloading are recorded in the audit log, like opening a customer.
 */
class MemberController extends Controller
{
    public function index(Request $r)
    {
        [$from, $days, $tz] = $this->window($r);
        $q = trim((string) ($r->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));

        return ['days' => $days, 'members' => MemberActivity::rows($from, $tz, $q ?: null)];
    }

    public function show(Request $r, User $user)
    {
        abort_unless($user->role === 'customer', 404);
        [$from, $days, $tz] = $this->window($r);
        AuditLog::record($r->user()->id, 'member_report_viewed', 'user', $user->id, ['days' => $days]);

        return ['member' => MemberActivity::rows($from, $tz, only: $user->id)->first(),
            // whether each account is connected right now, as the customer sees it
            'accounts' => rescue(fn () => collect(Trading::overview($user)['accounts'])
                ->map(fn ($a) => array_intersect_key($a, array_flip(['id', 'label', 'kind', 'connected', 'detail'])))->all(), []),
        ] + MemberActivity::detail($user, $from, $tz);
    }

    public function timeline(Request $r, User $user)
    {
        abort_unless($user->role === 'customer', 404);
        [$from] = $this->window($r);
        $d = $r->validate(['show' => ['nullable', 'in:'.implode(',', MemberActivity::SHOW)],
            'before' => ['nullable', 'regex:/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', 'date']]);

        return MemberActivity::timeline($user, $from, $d['show'] ?? 'all', $d['before'] ?? null);
    }

    /** Every member as one CSV row, for the chosen period. */
    public function export(Request $r)
    {
        [$from, $days, $tz] = $this->window($r);
        $rows = MemberActivity::rows($from, $tz);
        AuditLog::record($r->user()->id, 'member_activity_exported', null, null, ['days' => $days, 'rows' => $rows->count()]);

        return $this->csv('pipstream-members-'.$days.'d', ['name', 'email', 'joined', 'last_seen', 'days_active', 'visits', 'minutes', 'next_step', 'channels',
            'real_or_demo_metatrader_copying', 'signals_received', 'trades_copied', 'trades_open', 'practice_result', 'metatrader_result', 'failed_orders', 'signals_not_copied', 'feedback', 'problems_reported'],
            $rows->map(fn ($m) => [$m['name'], $m['email'], $m['joined'], $m['last_seen'], $m['days'], $m['visits'], $m['minutes'], $m['next_step'] ?? 'done', $m['channels'],
                $m['live'] ? 'yes' : 'no', $m['signals'], $m['trades'], $m['open'], $m['practice'], $m['metatrader'], $m['failed'], $m['skipped'], $m['feedback'], $m['reported']]));
    }

    /** One member's timeline for the chosen period, newest first, at most 5,000 entries. */
    public function exportTimeline(Request $r, User $user)
    {
        abort_unless($user->role === 'customer', 404);
        [$from, $days] = $this->window($r);
        $entries = MemberActivity::timeline($user, $from, limit: 5000)['entries'];
        AuditLog::record($r->user()->id, 'member_timeline_exported', 'user', $user->id, ['days' => $days, 'rows' => count($entries)]);

        return $this->csv('pipstream-member-'.$user->id.'-'.$days.'d', ['at_utc', 'type', 'what', 'detail'],
            collect($entries)->map(fn ($e) => [$e['at'], $e['group'], $e['title'], $e['note']]));
    }

    /** @return array{\Carbon\CarbonImmutable, int, string} start of the period, its days, the reader's time zone */
    private function window(Request $r): array
    {
        $d = $r->validate(['days' => ['nullable', 'integer', 'in:1,7,30,90'], 'tz' => ['nullable', 'string', 'max:60']]);
        $days = (int) ($d['days'] ?? 7);
        // a zone this server doesn't know (some browsers send retired names): days in UTC, not an error
        $tz = in_array($d['tz'] ?? '', timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $d['tz'] : 'UTC';

        return [MemberActivity::from($days, $tz), $days, $tz];
    }

    private function csv(string $name, array $head, iterable $rows)
    {
        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $head);
            foreach ($rows as $row) {
                fputcsv($out, array_map([AuditController::class, 'csvSafe'], $row));
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
