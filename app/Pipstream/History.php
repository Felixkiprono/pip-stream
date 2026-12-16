<?php

namespace App\Pipstream;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer automation history: what PipStream did with each signal for ONE customer.
 *
 * Scope (enforced in SQL, never in the browser): signals from channels the customer follows,
 * posted after they started following, plus any signal that produced one of their own trade
 * intents. Orders, positions and skip notices are always filtered by the customer's user_id.
 *
 * Outcomes only claim what was recorded:
 *  ignored      the parser did not read the post as a trading instruction
 *  no_action    parsed, but no rule of yours acted on it (rule off, shadow mode, filters)
 *  skipped      a safety rule or limit stopped it (the reason is stored)
 *  submitted    an order request was sent; no answer recorded yet
 *  no_response  an order request was sent and its 5 s window passed with no answer
 *  executed     the terminal/broker answered "filled" (practice: simulated fill)
 *  partial      some legs filled, some failed
 *  failed       the terminal/broker refused or the request failed
 */
class History
{
    public const OUTCOMES = ['ignored', 'no_action', 'skipped', 'submitted', 'no_response', 'executed', 'partial', 'failed'];

    public const DEFINITIONS = [
        'signal event' => 'A post PipStream read from a channel you follow, and what the parser understood.',
        'order request' => 'An instruction PipStream sent to your trading account (attempted, not yet a trade).',
        'broker response' => 'What your MetaTrader terminal or broker answered: filled, refused, or nothing.',
        'confirmed on account' => 'A position PipStream later saw open on your account with the broker\'s ticket.',
        'ignored' => 'Not copied. Each one says why in plain words: chat or results, no stop loss, or not clear enough to trade safely.',
        'no_action' => 'Understood, but none of your copy rules acted on it (rule off, filters, observe-only mode).',
        'skipped' => 'Stopped by a safety rule or one of your limits. The reason is shown.',
        'submitted' => 'Order request sent, no answer recorded yet.',
        'no_response' => 'Order request sent, but no answer arrived in time. Check your terminal.',
        'executed' => 'The terminal or broker reported the order filled. On the Practice account this is a simulated fill.',
        'partial' => 'Some legs filled and some failed.',
        'failed' => 'The terminal or broker refused the order, or it could not be sent.',
    ];

    /** Signals this customer may see. */
    public static function scope(string $userId): Builder
    {
        return DB::table('signals as s')->where(fn ($w) => $w
            ->whereExists(fn ($q) => $q->from('subscriptions as sub')->whereColumn('sub.channel_id', 's.channel_id')
                ->where('sub.user_id', $userId)->whereColumn('s.created_at', '>=', 'sub.created_at'))
            ->orWhereExists(fn ($q) => $q->from('trade_intents as ti')->whereColumn('ti.signal_id', 's.id')->where('ti.user_id', $userId)));
    }

    public static function visible(string $userId, string $signalId): bool
    {
        return self::scope($userId)->where('s.id', $signalId)->exists();
    }

    /** Filters shared by the list and the export. */
    public static function filtered(string $userId, array $f): Builder
    {
        $q = self::scope($userId);
        $orders = fn ($q2, array $statuses) => $q2->from('orders as o')->join('trade_intents as oi', 'oi.id', '=', 'o.intent_id')
            ->whereColumn('oi.signal_id', 's.id')->where('o.user_id', $userId)->whereIn('o.status', $statuses);
        $intents = fn ($q2) => $q2->from('trade_intents as i')->whereColumn('i.signal_id', 's.id')->where('i.user_id', $userId);
        $skips = fn ($q2) => $q2->from('notifications as n')->where('n.notifiable_id', $userId)
            ->whereRaw("n.data->>'kind' = 'signal_skipped'")->whereRaw("n.data->>'signal_id' = s.id");
        if (! empty($f['from'])) {
            $q->where('s.created_at', '>=', Carbon::parse($f['from'])->utc());
        }
        if (! empty($f['to'])) {
            $q->where('s.created_at', '<', Carbon::parse($f['to'])->utc()->addDay()->startOfDay());
        }
        if (! empty($f['channel'])) {
            $q->where('s.channel_id', $f['channel']);
        }
        if (! empty($f['symbol'])) {
            $q->where('s.symbol', strtoupper($f['symbol']));
        }
        if (! empty($f['account'])) {
            $q->whereExists(fn ($q2) => $intents($q2)->where('i.broker_account_id', $f['account']));
        }
        if (! empty($f['hide_noise'])) {   // the customer turned noise off: never list chat/promo posts
            $q->where(fn ($w) => $w->where('s.status', '<>', 'rejected')->orWhereNull('s.reason')->orWhereNotIn('s.reason', IgnoredPost::chatterCodes()));
        }
        match ($f['status'] ?? null) {
            'ignored' => $q->where('s.status', 'rejected')->when(in_array($f['ignored'] ?? null, ['missed', 'chatter'], true), fn ($q) => $f['ignored'] === 'chatter'
                ? $q->whereIn('s.reason', IgnoredPost::chatterCodes()) : $q->where(fn ($w) => $w->whereNull('s.reason')->orWhereNotIn('s.reason', IgnoredPost::chatterCodes()))),
            'executed' => $q->whereExists(fn ($q2) => $orders($q2, ['executed'])),
            'failed' => $q->whereExists(fn ($q2) => $orders($q2, ['failed', 'rejected'])),
            'skipped' => $q->whereExists($skips),
            'submitted' => $q->whereExists($intents)->whereNotExists(fn ($q2) => $orders($q2, ['executed', 'failed', 'rejected'])),
            'no_action' => $q->where('s.status', 'parsed')->whereNotExists($intents)->whereNotExists($skips),
            default => ($f['include_ignored'] ?? false) ? null : $q->where('s.status', 'parsed'),
        };

        return $q;
    }

    /** One summary row per signal, for a page of signals (a fixed number of queries per page). */
    public static function rows(string $userId, Collection $signals): array
    {
        $ids = $signals->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $channels = DB::table('channels')->whereIn('id', $signals->pluck('channel_id')->unique())->pluck('title', 'id');
        $intents = DB::table('trade_intents')->where('user_id', $userId)->whereIn('signal_id', $ids)->get(['id', 'signal_id', 'broker_account_id', 'expires_at', 'created_at']);
        $orders = DB::table('orders')->where('user_id', $userId)->whereIn('intent_id', $intents->pluck('id'))
            ->get(['intent_id', 'status', 'ticket', 'latency_ms', 'error', 'created_at']);
        $accounts = DB::table('broker_accounts')->where('user_id', $userId)->get(['id', 'label', 'connector'])->keyBy('id');
        $skips = DB::table('notifications')->where('notifiable_id', $userId)->whereRaw("data->>'kind' = 'signal_skipped'")
            ->whereRaw("data->>'signal_id' = any(?)", ['{'.implode(',', $ids).'}'])->get(['data'])
            ->map(fn ($n) => json_decode($n->data, true))->groupBy('signal_id');
        $profit = DB::table('positions')->where('user_id', $userId)->whereIn('signal_id', $ids)
            ->selectRaw("signal_id, sum(profit) filter (where closed_at is not null) p, count(*) filter (where closed_at is not null) n, count(*) filter (where status = 'open') o, sum(profit) filter (where status = 'open') op")
            ->groupBy('signal_id')->get()->keyBy('signal_id');
        $intentSignal = $intents->pluck('signal_id', 'id');
        $bySignal = $orders->groupBy(fn ($o) => $intentSignal[$o->intent_id]);

        return $signals->map(function ($s) use ($channels, $intents, $bySignal, $skips, $accounts, $profit) {
            $p = json_decode($s->payload, true) ?: [];
            $mine = $intents->where('signal_id', $s->id);
            $os = $bySignal[$s->id] ?? collect();
            $ok = $os->where('status', 'executed')->count();
            $bad = $os->whereIn('status', ['failed', 'rejected'])->count();
            $skip = ($skips[$s->id] ?? collect())->first();
            $outcome = match (true) {
                $s->status === 'rejected' => 'ignored',
                $ok > 0 && $bad > 0 => 'partial',
                $ok > 0 => 'executed',
                $bad > 0 => 'failed',
                $mine->isNotEmpty() && $os->isEmpty() => $mine->max('expires_at') < now()->subSeconds(10) ? 'no_response' : 'submitted',
                (bool) $skip => 'skipped',
                default => 'no_action',
            };
            $acc = $mine->pluck('broker_account_id')->unique()->map(fn ($id) => $accounts[$id] ?? null)->filter()
                ->map(fn ($a) => ['label' => $a->label, 'kind' => $a->connector === 'paper' ? 'practice' : 'broker'])->values();

            return [
                'id' => $s->id, 'at' => Carbon::parse($s->created_at)->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'posted_at' => $p['source']['posted_at'] ?? null,
                'channel_id' => $s->channel_id, 'channel' => $channels[$s->channel_id] ?? null, 'message_id' => (int) $s->message_id,
                'edit' => (int) $s->edit_version, 'kind' => $s->kind, 'symbol' => $s->symbol, 'side' => $s->side,
                'entry' => $p['entry'] ?? null, 'sl' => $p['sl'] ?? null, 'tps' => $p['tps'] ?? [],
                'parser' => $s->status, 'parser_reason' => $s->status === 'rejected' ? $s->reason : null,
                // why a post wasn't copied, in plain words (title, why, what you can do)
                'ignored' => $s->status === 'rejected' ? array_diff_key(IgnoredPost::explain($s->reason), ['code' => 1]) : null,
                // the post as received (or as read from its picture), so a missed post can be checked and tried again
                'text' => $s->status === 'rejected' ? mb_substr((string) ($p['raw_text'] ?? ''), 0, 1500) : null,
                'ocr_confidence' => $s->status === 'rejected' ? ($p['ocr_confidence'] ?? null) : null,
                'outcome' => $outcome, 'reason' => $skip['body'] ?? ($bad ? $os->whereIn('status', ['failed', 'rejected'])->first()->error : null),
                'legs' => $mine->count(), 'filled' => $ok, 'failed' => $bad,
                'latency_ms' => $os->where('status', 'executed')->min('latency_ms'),
                'tickets' => $os->pluck('ticket')->filter()->values(),
                'accounts' => $acc, 'closed_profit' => ($profit[$s->id]->n ?? 0) > 0 ? round((float) $profit[$s->id]->p, 2) : null,
                // the trades this signal opened on your accounts (links the Activity row to Trades)
                'positions' => ['open' => (int) ($profit[$s->id]->o ?? 0), 'closed' => (int) ($profit[$s->id]->n ?? 0),
                    'open_profit' => isset($profit[$s->id]->op) ? round((float) $profit[$s->id]->op, 2) : null],
                'trace_id' => $s->trace_id,
            ];
        })->values()->all();
    }

    /**
     * The verified lifecycle of one signal, stage by stage. Each stage says whether it is a
     * record of something PipStream did, an answer it received, or a confirmation seen on the
     * account. Missing stages are reported as not recorded, never filled in.
     */
    public static function stages(string $userId, string $signalId, array $story): array
    {
        $s = DB::table('signals')->where('id', $signalId)->first();
        $intents = DB::table('trade_intents')->where('user_id', $userId)->where('signal_id', $signalId)->orderBy('created_at')->get();
        $orders = DB::table('orders')->where('user_id', $userId)->whereIn('intent_id', $intents->pluck('id'))->orderBy('created_at')->get();
        $positions = collect($story['positions'] ?? []);
        $skip = DB::table('notifications')->where('notifiable_id', $userId)->whereRaw("data->>'kind' = 'signal_skipped'")
            ->whereRaw("data->>'signal_id' = ?", [$signalId])->orderBy('created_at')->first(['data', 'created_at']);
        $iso = fn ($t) => $t ? Carbon::parse($t)->utc()->format('Y-m-d\TH:i:s.v\Z') : null;
        $posted = $story['signal']['posted_at'] ?? null;
        $ms = fn ($a, $b) => $a && $b ? max(0, (int) round(Carbon::parse($a)->diffInMilliseconds(Carbon::parse($b), true))) : null;
        $practice = $intents->first() && DB::table('broker_accounts')->where('id', $intents->first()->broker_account_id)->value('connector') === 'paper';

        $out = [];
        $out[] = ['stage' => 'received', 'record' => 'recorded', 'status' => 'done', 'at' => $iso($posted ?? $s->created_at),
            'label' => 'Post received from '.($story['channel']['title'] ?? 'the channel'), 'detail' => $posted ? null : 'Channel post time not recorded; PipStream\'s receive time shown.'];
        $out[] = ['stage' => 'parsed', 'record' => 'recorded', 'status' => $s->status === 'parsed' ? 'done' : 'stopped', 'at' => $iso($s->created_at),
            'ms' => $ms($posted, $s->created_at),
            'label' => $s->status === 'parsed' ? 'Read as '.strtoupper((string) $s->kind).' '.($s->symbol ?? '').' '.strtoupper((string) $s->side) : 'Not copied: '.IgnoredPost::explain($s->reason)['title'],
            'detail' => $s->status === 'parsed' ? null : trim(IgnoredPost::explain($s->reason)['why'].' '.(IgnoredPost::explain($s->reason)['tip'] ?? ''))];
        if ($s->status !== 'parsed') {
            return $out;
        }
        if ($skip) {
            $out[] = ['stage' => 'validated', 'record' => 'recorded', 'status' => 'stopped', 'at' => $iso($skip->created_at),
                'label' => 'Stopped by a safety rule or limit', 'detail' => json_decode($skip->data, true)['body'] ?? null];
        } elseif ($intents->isNotEmpty()) {
            $out[] = ['stage' => 'validated', 'record' => 'recorded', 'status' => 'done', 'at' => $iso($intents->first()->created_at),
                'ms' => $ms($s->created_at, $intents->first()->created_at), 'label' => 'Passed your rules and limits; sized into '.$intents->count().' order'.($intents->count() === 1 ? '' : 's')];
        } else {
            $out[] = ['stage' => 'validated', 'record' => 'not_recorded', 'status' => 'none', 'at' => null,
                'label' => 'No rule of yours acted on it', 'detail' => 'Your copy rule for this channel was off, in observe-only mode, or its filters excluded this signal.'];

            return $out;
        }
        foreach ($intents as $i) {
            $p = json_decode($i->payload, true) ?: [];
            $o = $orders->firstWhere('intent_id', $i->id);
            $leg = 'Leg'.($p['tp_index'] ? ' TP'.$p['tp_index'] : '').': '.strtoupper((string) ($p['action'] ?? $i->action)).' '.($p['side'] ?? '').' '.($p['volume'] ?? '').' '.($p['symbol'] ?? '');
            $out[] = ['stage' => 'submitted', 'record' => 'attempted', 'status' => 'done', 'at' => $iso($i->created_at), 'label' => 'Order request sent · '.trim($leg),
                'detail' => trim(($p['sl'] ? 'SL '.$p['sl'].' ' : '').($p['tp'] ? 'TP '.$p['tp'] : '')) ?: null, 'intent_id' => $i->id];
            if ($o) {
                $out[] = ['stage' => 'response', 'record' => 'response', 'status' => $o->status === 'executed' ? 'done' : 'failed', 'at' => $iso($o->created_at),
                    'ms' => $o->latency_ms, 'label' => $o->status === 'executed'
                        ? ($practice ? 'Practice account: simulated fill' : 'Terminal reported filled').($o->price ? ' @ '.$o->price : '').($o->ticket ? ' · ticket #'.$o->ticket : '')
                        : 'Refused: '.($o->error ?: $o->status), 'detail' => $o->status === 'executed' ? null : self::explain((string) $o->error)];
                $pos = $o->ticket ? $positions->first(fn ($x) => (string) ($x['ticket'] ?? '') === (string) $o->ticket) : null;
                if ($pos) {
                    $out[] = ['stage' => 'confirmed', 'record' => 'confirmed', 'status' => 'done', 'at' => $iso($pos['opened_at']),
                        'label' => ($practice ? 'Practice position open' : 'Position confirmed on your account').' · #'.$pos['ticket']];
                }
            } else {
                $late = Carbon::parse($i->expires_at)->lt(now()->subSeconds(10));
                $out[] = ['stage' => 'response', 'record' => 'not_recorded', 'status' => $late ? 'unknown' : 'waiting', 'at' => null,
                    'label' => $late ? 'No answer recorded from the terminal' : 'Waiting for the terminal\'s answer',
                    'detail' => $late ? 'The order may or may not have been placed. Check your MetaTrader terminal\'s Trade tab before acting again.' : null];
            }
        }
        foreach ($story['timeline'] ?? [] as $t) {
            if (in_array($t['step'], ['followup', 'closed'], true)) {
                $out[] = ['stage' => $t['step'], 'record' => $t['step'] === 'closed' ? 'confirmed' : 'recorded', 'status' => 'done', 'at' => $t['at'], 'label' => $t['label']];
            }
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']) ?: 0);

        return $out;
    }

    /** The copy-rule settings that applied when the signal arrived (from copy_rule_versions), or null if not retained. */
    public static function settingsAt(string $userId, string $channelId, string $at, ?string $ruleId = null): ?array
    {
        $ruleId ??= DB::table('copy_rules')->where('user_id', $userId)->where('channel_id', $channelId)->value('id');
        if (! $ruleId) {
            return null;
        }
        $v = DB::table('copy_rule_versions')->where('copy_rule_id', $ruleId)->where('user_id', $userId)->where('valid_from', '<=', $at)
            ->orderByDesc('valid_from')->first();
        if (! $v) {
            return ['retained' => false, 'note' => 'Settings history starts on '.Carbon::parse(DB::table('copy_rule_versions')->where('copy_rule_id', $ruleId)->min('valid_from') ?? now())->format('j M Y').'; the settings used for this older signal were not recorded.'];
        }
        $set = json_decode($v->settings, true) ?: [];
        $acc = DB::table('broker_accounts')->where('id', $set['broker_account_id'] ?? '')->where('user_id', $userId)->first(['label', 'connector']);

        return ['retained' => true, 'since' => Carbon::parse($v->valid_from)->utc()->format('Y-m-d\TH:i:s\Z'),
            'enabled' => (bool) ($set['enabled'] ?? false), 'mode' => $set['mode'] ?? null, 'sizing_mode' => $set['sizing_mode'] ?? null,
            'fixed_lots' => $set['fixed_lots'] ?? null, 'risk_pct' => $set['risk_pct'] ?? null, 'multiplier' => $set['multiplier'] ?? null,
            'max_lot' => $set['max_lot'] ?? null, 'tp_split' => $set['tp_split'] ?? null,
            'filters' => $set['filters'] ?? [], 'limits' => $set['limits'] ?? [],
            'account' => $acc ? ['label' => $acc->label, 'kind' => $acc->connector === 'paper' ? 'practice' : 'broker'] : null];
    }

    /** Plain-language next step for common broker/terminal errors. */
    public static function explain(string $error): ?string
    {
        $e = strtolower($error);

        return match (true) {
            str_contains($e, 'offline') || str_contains($e, 'no answer') || str_contains($e, 'timeout') => 'Your MetaTrader terminal did not answer. Check it is open, logged in and the PipStream EA is attached with AutoTrading on.',
            str_contains($e, 'autotrading') || str_contains($e, 'trade disabled') || str_contains($e, 'not allowed') => 'Trading is switched off in the terminal or by the broker. Turn on AutoTrading and check the account can trade this symbol.',
            str_contains($e, 'symbol') => 'The broker does not offer this symbol under that name. Add a symbol mapping (for example XAUUSD → XAUUSD.m) on the Brokers page.',
            str_contains($e, 'volume') || str_contains($e, 'lot') => 'The trade size is outside what the broker allows for this symbol. Adjust the lot size in the channel\'s copy settings.',
            str_contains($e, 'money') || str_contains($e, 'margin') => 'Not enough free margin for this trade. Reduce the size or add funds.',
            str_contains($e, 'market closed') || str_contains($e, 'closed') => 'The market was closed for this symbol at that time.',
            str_contains($e, 'expired') => 'The order request expired before the terminal took it (PipStream never sends an old open order late).',
            $e === '' => null,
            default => 'If this keeps happening, send it to support with the trace id below.',
        };
    }
}
