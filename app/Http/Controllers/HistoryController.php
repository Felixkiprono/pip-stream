<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Pipstream\History;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Automation history (customer): list, one signal's verified lifecycle, read-only replay, export.
 * Every query is scoped to the signed-in customer in History::scope; there is no admin bypass here.
 *
 * Replay safety: nothing in this controller writes to trade_intents, orders or positions or
 * publishes to the engine bus. Replay only reads what was recorded (tests assert this).
 */
class HistoryController extends Controller
{
    private function filters(Request $r): array
    {
        return $r->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'channel' => ['nullable', 'string', 'max:40'],
            'account' => ['nullable', 'string', 'max:40'], 'symbol' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'in:'.implode(',', History::OUTCOMES)], 'include_ignored' => ['nullable', 'boolean'],
            'ignored' => ['nullable', 'in:missed,chatter'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'tz' => ['nullable', 'timezone:all'],
            'format' => ['nullable', 'in:csv,json'],
        ]);
    }

    public function index(Request $r)
    {
        $u = $r->user();
        $f = $this->filters($r) + ['hide_noise' => (bool) $u->hide_noise];
        $per = 25;
        $page = (int) ($f['page'] ?? 1);
        $q = History::filtered($u->id, $f);
        $signals = (clone $q)->orderByDesc('s.created_at')->offset(($page - 1) * $per)->limit($per + 1)
            ->get(['s.id', 's.channel_id', 's.message_id', 's.edit_version', 's.status', 's.kind', 's.symbol', 's.side', 's.reason', 's.payload', 's.trace_id', 's.created_at']);

        return [
            'rows' => History::rows($u->id, $signals->take($per)),
            // signals per outcome under the same filters, for the outcome tabs
            'counts' => collect(['all' => null, 'executed' => 'executed', 'failed' => 'failed', 'skipped' => 'skipped', 'submitted' => 'submitted', 'no_action' => 'no_action', 'ignored' => 'ignored'])
                ->map(fn ($st) => History::filtered($u->id, ['status' => $st] + array_diff_key($f, ['ignored' => 1]))->count())
                // the parsing log's tabs: missed signals vs chat and promos
                ->put('missed', History::filtered($u->id, ['status' => 'ignored', 'ignored' => 'missed'] + $f)->count())
                ->put('chatter', History::filtered($u->id, ['status' => 'ignored', 'ignored' => 'chatter'] + $f)->count()),
            'page' => $page, 'more' => $signals->count() > $per,
            'channels' => DB::table('subscriptions')->join('channels', 'channels.id', '=', 'subscriptions.channel_id')
                ->where('subscriptions.user_id', $u->id)->orderBy('channels.title')->get(['channels.id', 'channels.title']),
            'accounts' => DB::table('broker_accounts')->where('user_id', $u->id)->get(['id', 'label', 'connector'])
                ->map(fn ($a) => ['id' => $a->id, 'label' => $a->label, 'kind' => $a->connector === 'paper' ? 'practice' : 'broker']),
            'definitions' => History::DEFINITIONS,
            'hide_noise' => (bool) $u->hide_noise,
        ];
    }

    public function show(Request $r, string $signal, DetailController $detail)
    {
        $u = $r->user();
        abort_unless(History::visible($u->id, $signal), 404);
        $story = $detail->story($u->id, $signal);
        $s = DB::table('signals')->where('id', $signal)->first(['channel_id', 'created_at', 'trace_id']);
        $ruleId = DB::table('trade_intents')->where('user_id', $u->id)->where('signal_id', $signal)->value('copy_rule_id');

        return [
            'detail' => $story,
            'stages' => History::stages($u->id, $signal, $story ?? []),
            'settings' => History::settingsAt($u->id, $s->channel_id, (string) $s->created_at, $ruleId),
            'trace_id' => $s->trace_id,
            'definitions' => History::DEFINITIONS,
        ];
    }

    /**
     * "Inspect execution": a read-only reconstruction from the recorded inputs, the settings
     * snapshot and the recorded stages. It never re-runs the signal against today's settings or
     * prices and cannot place, change or close an order.
     */
    public function replay(Request $r, string $signal, DetailController $detail)
    {
        $data = $this->show($r, $signal, $detail);
        AuditLog::record($r->user()->id, 'history_replayed', 'signal', $signal, ['external_actions_possible' => false]);

        return $data + ['replay' => [
            'mode' => 'read_only',
            'external_actions_possible' => false,
            'source' => 'recorded',
            'limits' => [
                'Shows only what PipStream recorded at the time. It does not re-run the signal.',
                'Market prices, spreads and your broker\'s state at that moment are not stored, so a result cannot be recomputed.',
                'Settings shown are the snapshot that applied then, not your current settings.',
                'To try a signal again safely, use "Test a signal" on the channel with your Practice or a demo account.',
            ],
        ]];
    }

    /** CSV or JSON of the customer's own history. Streamed (never stored, so no download link to leak or expire). */
    public function export(Request $r)
    {
        $u = $r->user();
        $f = $this->filters($r);
        $from = isset($f['from']) ? Carbon::parse($f['from']) : now()->subDays(30);
        $to = isset($f['to']) ? Carbon::parse($f['to']) : now();
        abort_if($from->diffInDays($to, true) > 366, 422, 'Export at most one year at a time.');
        $f['from'] = $from->toDateString();
        $f['to'] = $to->toDateString();
        $tz = $f['tz'] ?? 'UTC';
        $format = $f['format'] ?? 'csv';
        $q = History::filtered($u->id, $f)->orderBy('s.created_at')->limit(5000);
        AuditLog::record($u->id, 'history_exported', 'user', $u->id, ['format' => $format, 'from' => $f['from'], 'to' => $f['to'],
            'filters' => array_intersect_key($f, array_flip(['channel', 'account', 'symbol', 'status']))]);
        $name = 'pipstream-history-'.$f['from'].'-to-'.$f['to'].'.'.$format;
        $cols = ['received_utc', 'received_local', 'channel', 'message_id', 'edit', 'kind', 'symbol', 'side', 'entry', 'sl', 'tps',
            'parser', 'outcome', 'reason', 'order_legs', 'filled_legs', 'failed_legs', 'fastest_fill_ms', 'tickets', 'accounts', 'closed_profit', 'trace_id'];
        $line = function (array $row) use ($tz) {
            $at = Carbon::parse($row['at']);

            return [$row['at'], $at->copy()->setTimezone($tz)->format('Y-m-d H:i:s'), $row['channel'], $row['message_id'], $row['edit'], $row['kind'],
                $row['symbol'], $row['side'], is_array($row['entry']) ? json_encode($row['entry']) : $row['entry'], $row['sl'],
                implode(' ', (array) $row['tps']), $row['parser'], $row['outcome'], $row['reason'] ?? ($row['ignored'] ? $row['ignored']['title'] : null), $row['legs'], $row['filled'], $row['failed'],
                $row['latency_ms'], implode(' ', $row['tickets']->all()), collect($row['accounts'])->map(fn ($a) => $a['label'].' ('.$a['kind'].')')->implode('; '),
                $row['closed_profit'], $row['trace_id']];
        };

        return response()->stream(function () use ($q, $u, $format, $cols, $line, $tz, $f) {
            $out = fopen('php://output', 'w');
            $meta = ['generated_at_utc' => now()->utc()->toIso8601String(), 'timezone' => $tz, 'from' => $f['from'], 'to' => $f['to'], 'max_rows' => 5000];
            if ($format === 'csv') {
                fputcsv($out, array_merge(...array_map(fn ($k, $v) => [$k, $v], array_keys($meta), $meta)));
                fputcsv($out, $cols);
            } else {
                fwrite($out, substr(json_encode($meta + ['definitions' => History::DEFINITIONS]), 0, -1).',"rows":[');
            }
            $first = true;
            foreach ($q->get(['s.id', 's.channel_id', 's.message_id', 's.edit_version', 's.status', 's.kind', 's.symbol', 's.side', 's.reason', 's.payload', 's.trace_id', 's.created_at'])
                ->chunk(200) as $chunk) {
                foreach (History::rows($u->id, $chunk) as $row) {
                    if ($format === 'csv') {
                        fputcsv($out, array_map(fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'".$v : $v, $line($row)));
                    } else {
                        fwrite($out, ($first ? '' : ',').json_encode(array_combine($cols, $line($row))));
                    }
                    $first = false;
                }
            }
            if ($format === 'json') {
                fwrite($out, ']}');
            }
            fclose($out);
        }, 200, ['Content-Type' => $format === 'json' ? 'application/json' : 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store',
            'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }
}
