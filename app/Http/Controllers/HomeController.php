<?php

namespace App\Http\Controllers;

use App\Models\Position;
use App\Notifications\InboxMessage;
use App\Pipstream\Accounts;
use App\Pipstream\Bus;
use App\Pipstream\KillSwitch;
use App\Pipstream\Trading;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function home(Request $r, KillSwitch $kill, Accounts $accounts)
    {
        $u = $r->user();
        $open = Position::where('user_id', $u->id)->where('status', 'open')->orderByDesc('opened_at')->limit(20)->get();
        $today = DB::table('orders')->where('user_id', $u->id)->where('created_at', '>=', now()->startOfDay())
            ->selectRaw("count(*) filter (where action='open' and status='executed') as opened, count(*) filter (where status='failed') as failed")
            ->first();
        $closedToday = Position::where('user_id', $u->id)->where('status', 'closed')->where('closed_at', '>=', now()->startOfDay())
            ->sum('profit');
        $chanTitles = DB::table('channels')->pluck('title', 'id');
        $account = $this->accountOf(DB::table('broker_accounts')->where('user_id', $u->id)->get(['id', 'label', 'connector'])->keyBy('id'));
        $signals = DB::table('signals')->join('subscriptions', 'subscriptions.channel_id', '=', 'signals.channel_id')
            ->where('subscriptions.user_id', $u->id)->where('signals.status', 'parsed')
            ->orderByDesc('signals.created_at')->limit(8)
            ->get(['signals.id', 'signals.channel_id', 'signals.kind', 'signals.symbol', 'signals.side', 'signals.created_at', 'signals.payload']);

        return [
            'paused' => $kill->isOn($u->id),
            'global_pause' => $kill->isOn(null),
            'onboarding' => $accounts->onboarding($u),
            'telegram' => optional($u->telegramAccounts()->orderByDesc('created_at')->first(), fn ($a) => ['linked' => $a->isLinked(), 'status' => $a->status]),
            'today' => ['opened' => (int) $today->opened, 'failed' => (int) $today->failed, 'closed_profit' => (float) $closedToday],
            'positions' => $open->map(fn ($p) => [
                'id' => $p->id, 'ticket' => $p->ticket, 'symbol' => $p->symbol, 'side' => $p->side, 'volume' => $p->volume,
                'open_price' => $p->open_price, 'sl' => $p->sl, 'tp' => $p->tp, 'tp_index' => $p->tp_index,
                'channel' => $chanTitles[$p->channel_id] ?? null, 'opened_at' => $p->opened_at, 'profit' => $p->profit,
                'account' => $account($p->broker_account_id)]),
            'signals' => $signals->map(fn ($s) => ['id' => $s->id, 'channel' => $chanTitles[$s->channel_id] ?? null,
                'kind' => $s->kind, 'symbol' => $s->symbol, 'side' => $s->side, 'at' => $s->created_at,
                'summary' => self::summary(json_decode($s->payload, true))]),
            'unread' => $u->unreadNotifications()->count(),
        ];
    }

    private static function summary(array $p): string
    {
        return match ($p['kind'] ?? null) {
            'open' => strtoupper($p['side'] ?? '').' '.$p['symbol'].(isset($p['sl']) ? ' · SL '.$p['sl'] : '').
                (! empty($p['tps']) ? ' · TP '.implode(' / ', $p['tps']) : ''),
            'modify' => ($p['move_sl_to_entry'] ?? false) ? 'Move SL to entry' : 'Update SL/TP',
            'close' => 'Close '.(($p['close_fraction'] ?? 1) < 1 ? round($p['close_fraction'] * 100).'%' : 'all'),
            'options' => strtoupper($p['options']['contract'] ?? '').' '.$p['symbol'].' '.($p['options']['duration'] ?? '').($p['options']['duration_unit'] ?? ''),
            default => '',
        };
    }

    /**
     * Live updates: a fingerprint of everything on the customer's screens (signals from their
     * channels, their positions, orders and alerts). The app polls this every couple of seconds
     * and refetches only when it changes, so new signals and trades show without a refresh.
     */
    public function pulse(Request $r)
    {
        $id = $r->user()->id;
        $row = DB::selectOne(<<<'SQL'
            select
              (select max(s.created_at) from signals s join subscriptions sub on sub.channel_id = s.channel_id
                 where sub.user_id = :u1) as sig,
              (select count(*) || ':' || coalesce(max(opened_at)::text, '') || ':' || coalesce(max(closed_at)::text, '')
                 || ':' || coalesce(sum(coalesce(sl, 0) + coalesce(tp, 0) + coalesce(volume, 0) + coalesce(profit, 0)), 0)
                 from positions where user_id = :u2) as pos,
              (select max(created_at) from orders where user_id = :u3) as ord,
              (select count(*) || ':' || coalesce(max(created_at)::text, '') || ':' || count(read_at)
                 from notifications where notifiable_id = :u4) as al
            SQL, ['u1' => $id, 'u2' => $id, 'u3' => $id, 'u4' => $id]);

        return ['v' => md5(json_encode($row))];
    }

    /** Practice or live, and the live numbers of each account. Polled every few seconds by Home. */
    public function trading(Request $r)
    {
        return Trading::overview($r->user());
    }

    /** Charts and numbers for the customer's own activity (last N days, their channels only). */
    public function stats(Request $r)
    {
        $f = $r->validate(['days' => ['nullable', 'integer', 'in:7,14,30,90'], 'money' => ['nullable', 'in:practice,live']]);
        $days = (int) ($f['days'] ?? 14);
        $u = $r->user()->id;
        // practice money and MetaTrader results are never added together when one is asked for
        $ids = DB::table('broker_accounts')->where('user_id', $u)
            ->when($f['money'] ?? null, fn ($q, $m) => $q->where('connector', $m === 'practice' ? '=' : '!=', 'paper'))->pluck('id')->all();
        $in = '{'.implode(',', $ids).'}';
        $from = now()->startOfDay()->subDays($days - 1);
        $series = collect(DB::select(<<<'SQL'
            with d as (select generate_series(:from1::date, current_date, interval '1 day')::date as day)
            select d.day,
              (select count(*) from signals s join subscriptions sub on sub.channel_id = s.channel_id and sub.user_id = :u1
                 where s.status = 'parsed' and s.created_at::date = d.day) as signals,
              (select count(*) from signals s join subscriptions sub on sub.channel_id = s.channel_id and sub.user_id = :u2
                 where s.status = 'rejected' and s.created_at::date = d.day) as ignored,
              (select count(*) from positions p where p.user_id = :u3 and p.broker_account_id = any(:a1::text[]) and p.opened_at::date = d.day) as opened,
              (select coalesce(sum(profit), 0) from positions p where p.user_id = :u4 and p.broker_account_id = any(:a2::text[]) and p.status = 'closed' and p.closed_at::date = d.day) as pnl
            from d order by d.day
            SQL, ['from1' => $from->toDateString(), 'u1' => $u, 'u2' => $u, 'u3' => $u, 'u4' => $u, 'a1' => $in, 'a2' => $in]))
            ->map(fn ($x) => ['day' => $x->day, 'signals' => (int) $x->signals, 'ignored' => (int) $x->ignored,
                'opened' => (int) $x->opened, 'pnl' => round((float) $x->pnl, 2)]);

        $closed = DB::table('positions')->where('user_id', $u)->whereIn('broker_account_id', $ids)->where('status', 'closed');
        $t = DB::table('positions')->where('user_id', $u)->whereIn('broker_account_id', $ids)->selectRaw(<<<'SQL'
            count(*) as total, count(*) filter (where status = 'open') as open,
            count(*) filter (where status = 'closed') as closed,
            count(*) filter (where status = 'closed' and profit > 0) as wins,
            count(*) filter (where status = 'closed' and profit < 0) as losses,
            coalesce(sum(profit) filter (where status = 'closed'), 0) as pnl,
            max(profit) filter (where status = 'closed') as best, min(profit) filter (where status = 'closed') as worst
            SQL)->first();
        $latency = DB::table('orders')->where('user_id', $u)->whereIn('broker_account_id', $ids)->where('action', 'open')->where('status', 'executed')
            ->where('created_at', '>=', $from)->selectRaw('percentile_cont(0.5) within group (order by latency_ms) as p')->value('p');

        $channels = DB::table('subscriptions')->join('channels', 'channels.id', '=', 'subscriptions.channel_id')
            ->where('subscriptions.user_id', $u)->get(['channels.id', 'channels.title'])
            ->map(function ($c) use ($u, $from, $ids) {
                $s = DB::table('signals')->where('channel_id', $c->id)->where('created_at', '>=', $from)
                    ->selectRaw("count(*) filter (where status='parsed') as parsed, count(*) filter (where status='rejected') as ignored")->first();
                $p = DB::table('positions')->where('user_id', $u)->whereIn('broker_account_id', $ids)->where('channel_id', $c->id)->where('opened_at', '>=', $from)
                    ->selectRaw("count(*) as trades, coalesce(sum(profit) filter (where status='closed'), 0) as pnl")->first();

                return ['id' => $c->id, 'title' => $c->title, 'signals' => (int) $s->parsed, 'ignored' => (int) $s->ignored,
                    'trades' => (int) $p->trades, 'pnl' => round((float) $p->pnl, 2)];
            })->sortByDesc('signals')->values();

        $symbols = DB::table('positions')->where('user_id', $u)->whereIn('broker_account_id', $ids)->where('opened_at', '>=', $from)
            ->selectRaw("symbol, count(*) as trades, coalesce(sum(profit) filter (where status='closed'), 0) as pnl")
            ->groupBy('symbol')->orderByDesc('trades')->limit(6)->get()
            ->map(fn ($x) => ['symbol' => $x->symbol, 'trades' => (int) $x->trades, 'pnl' => round((float) $x->pnl, 2)]);

        // cumulative closed P/L, all time, for the equity curve
        $curve = $closed->clone()->orderBy('closed_at')->get(['closed_at', 'profit'])
            ->reduce(function ($acc, $p) {
                $last = $acc ? end($acc)['v'] : 0;
                $acc[] = ['t' => $p->closed_at, 'v' => round($last + (float) $p->profit, 2)];

                return $acc;
            }, []);

        return [
            'days' => $days,
            'series' => $series,
            'totals' => ['trades' => (int) $t->total, 'open' => (int) $t->open, 'closed' => (int) $t->closed,
                'wins' => (int) $t->wins, 'losses' => (int) $t->losses, 'pnl' => round((float) $t->pnl, 2),
                'best' => $t->best !== null ? (float) $t->best : null, 'worst' => $t->worst !== null ? (float) $t->worst : null,
                'win_rate' => ($t->wins + $t->losses) ? round(100 * $t->wins / ($t->wins + $t->losses)) : null,
                'latency_ms' => $latency !== null ? (int) round($latency) : null],
            'channels' => $channels,
            'symbols' => $symbols,
            'curve' => array_slice($curve, -200),
        ];
    }

    /**
     * The customer's trades (positions), newest first. Optional filters: status (open|closed),
     * account, signal. Counts and day totals cover every matching trade, not just this page.
     * Closed trades are ordered and grouped by close time (the day the P&L landed).
     */
    public function trades(Request $r)
    {
        $u = $r->user();
        $f = $r->validate(['status' => ['nullable', 'in:open,closed'], 'account' => ['nullable', 'string', 'max:40'],
            'signal' => ['nullable', 'string', 'max:40'], 'tz' => ['nullable', 'timezone:all']]);
        $chanTitles = DB::table('channels')->pluck('title', 'id');
        $accounts = DB::table('broker_accounts')->where('user_id', $u->id)->orderBy('created_at')->get(['id', 'label', 'connector'])->keyBy('id');
        $base = fn () => Position::where('user_id', $u->id)
            ->when($f['account'] ?? null, fn ($q, $a) => $q->where('broker_account_id', $a))
            ->when($f['signal'] ?? null, fn ($q, $s) => $q->where('signal_id', $s));
        $status = $f['status'] ?? null;
        $at = $status === 'closed' ? 'closed_at' : 'opened_at';
        $pos = $base()->when($status, fn ($q) => $q->where('status', $status))->orderByDesc($at)->orderByDesc('id')->paginate(30);
        $items = collect($pos->items());
        $account = $this->accountOf($accounts);
        // day totals in the customer's time zone, over all matching trades on the days shown
        $tz = $f['tz'] ?? 'UTC';
        $day = fn ($t) => $t ? Carbon::parse($t)->setTimezone($tz)->toDateString() : null;
        $days = $items->map(fn ($p) => $day($p->{$at}))->filter()->unique()->values();
        $totals = $days->isEmpty() ? collect() : $base()->when($status, fn ($q) => $q->where('status', $status))
            ->whereRaw("({$at} at time zone ?)::date = any(?::date[])", [$tz, '{'.$days->implode(',').'}'])
            ->selectRaw("({$at} at time zone ?)::date as d, count(*) as n, coalesce(sum(profit), 0) as p", [$tz])
            ->groupBy('d')->get()->map(fn ($x) => ['day' => (string) $x->d, 'trades' => (int) $x->n, 'profit' => round((float) $x->p, 2)])->values();
        $failed = fn () => DB::table('orders')->where('user_id', $u->id)->whereIn('status', ['failed', 'rejected'])
            ->when($f['account'] ?? null, fn ($q, $a) => $q->where('broker_account_id', $a))
            ->when($f['signal'] ?? null, fn ($q, $s) => $q->whereIn('intent_id', DB::table('trade_intents')->where('user_id', $u->id)->where('signal_id', $s)->select('id')));

        return ['trades' => $this->tradeRows($u->id, $items, $chanTitles, $account),
            // orders the broker or terminal refused, with its answer
            'failed' => $failed()->orderByDesc('created_at')->limit(30)->get(['id', 'action', 'status', 'symbol', 'side', 'volume', 'error', 'latency_ms', 'created_at', 'broker_account_id'])
                ->map(fn ($o) => (array) $o + ['account' => $account($o->broker_account_id)]),
            'counts' => ['open' => $base()->where('status', 'open')->count(), 'closed' => $base()->where('status', 'closed')->count(),
                'failed' => $failed()->count()],
            'days' => $totals,
            'accounts' => $accounts->values()->map(fn ($a) => $account($a->id)),
            'next' => $pos->hasMorePages() ? $pos->currentPage() + 1 : null];
    }

    /** Account label and kind for a trade row, from the customer's own accounts. */
    private function accountOf($accounts): \Closure
    {
        return fn ($id) => ['id' => $id, 'label' => $accounts[$id]->label ?? null, 'practice' => ($accounts[$id]->connector ?? '') === 'paper'];
    }

    /** Trade rows with what the terminal answered when it opened each one: fill time and speed. */
    private function tradeRows(string $userId, $items, $chanTitles, \Closure $account)
    {
        $opens = DB::table('orders')->where('user_id', $userId)->where('action', 'open')->where('status', 'executed')
            ->whereIn('ticket', $items->pluck('ticket'))->get(['broker_account_id', 'ticket', 'latency_ms', 'created_at'])
            ->keyBy(fn ($o) => $o->broker_account_id.'|'.$o->ticket);

        // channels where this customer's trades can be halved by hand (Algorithm)
        $halving = \App\Models\User::find($userId)?->isSuperadmin() || DB::table('users')->where('id', $userId)->value('algo_access')
            ? DB::table('copy_rules')->where('user_id', $userId)->where('enabled', true)->whereRaw("limits->>'strategy' is not null")
                ->get(['channel_id', 'broker_account_id'])->map(fn ($x) => $x->channel_id.'|'.$x->broker_account_id)->flip()->all() : [];

        return $items->map(function ($p) use ($chanTitles, $opens, $account, $halving) {
            $o = $opens[$p->broker_account_id.'|'.$p->ticket] ?? null;

            return [
                'id' => $p->id, 'ticket' => $p->ticket, 'symbol' => $p->symbol, 'side' => $p->side, 'volume' => $p->volume,
                'open_price' => $p->open_price, 'close_price' => $p->close_price, 'sl' => $p->sl, 'tp' => $p->tp, 'tp_index' => $p->tp_index,
                'status' => $p->status, 'profit' => $p->profit, 'channel' => $chanTitles[$p->channel_id] ?? null, 'signal_id' => $p->signal_id,
                'opened_at' => $p->opened_at, 'closed_at' => $p->closed_at, 'account' => $account($p->broker_account_id),
                'latency_ms' => $o->latency_ms ?? null, 'filled_at' => $o->created_at ?? null]
                + (isset($halving[$p->channel_id.'|'.$p->broker_account_id]) ? ['halving' => true] : []);
        })->values();
    }

    /**
     * Position log: the customer's trades grouped by the signal that opened them, newest signal
     * first. A group is open while any of its positions is open. Filters: status, account.
     */
    public function positions(Request $r)
    {
        $u = $r->user();
        $f = $r->validate(['status' => ['nullable', 'in:open,closed'], 'account' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000']]);
        $per = 30;
        $page = (int) ($f['page'] ?? 1);
        $accounts = DB::table('broker_accounts')->where('user_id', $u->id)->orderBy('created_at')->get(['id', 'label', 'connector'])->keyBy('id');
        $account = $this->accountOf($accounts);
        $base = fn () => DB::table('positions')->where('user_id', $u->id)->when($f['account'] ?? null, fn ($q, $a) => $q->where('broker_account_id', $a));
        $grouped = fn () => $base()->groupBy('signal_id')
            ->selectRaw("signal_id, max(opened_at) as last, count(*) as n, count(*) filter (where status = 'open') as o, sum(profit) as p");
        $groups = $grouped()
            ->when(($f['status'] ?? null) === 'open', fn ($q) => $q->havingRaw("count(*) filter (where status = 'open') > 0"))
            ->when(($f['status'] ?? null) === 'closed', fn ($q) => $q->havingRaw("count(*) filter (where status = 'open') = 0"))
            ->orderByDesc('last')->orderByDesc('signal_id')->offset(($page - 1) * $per)->limit($per + 1)->get();
        $more = $groups->count() > $per;
        $groups = $groups->take($per);
        $ids = $groups->pluck('signal_id');
        $legs = Position::where('user_id', $u->id)->whereIn('signal_id', $ids)
            ->when($f['account'] ?? null, fn ($q, $a) => $q->where('broker_account_id', $a))->orderBy('tp_index')->orderBy('opened_at')->get();
        $rows = $this->tradeRows($u->id, $legs, DB::table('channels')->whereIn('id', $legs->pluck('channel_id')->unique())->pluck('title', 'id'), $account)->groupBy('signal_id');
        $signals = DB::table('signals')->whereIn('id', $ids)->get(['id', 'symbol', 'side'])->keyBy('id');
        $all = DB::query()->fromSub($grouped(), 'g');

        return [
            'groups' => $groups->map(function ($g) use ($rows, $signals) {
                $legs = $rows[$g->signal_id] ?? collect();
                $first = $legs->first();

                return ['signal_id' => $g->signal_id, 'symbol' => $signals[$g->signal_id]->symbol ?? $first['symbol'] ?? null,
                    'side' => $signals[$g->signal_id]->side ?? $first['side'] ?? null, 'channel' => $first['channel'] ?? null,
                    'at' => Carbon::parse($g->last)->utc()->format('Y-m-d\TH:i:s\Z'), 'positions' => (int) $g->n, 'open' => (int) $g->o,
                    'profit' => $g->p === null ? null : round((float) $g->p, 2), 'legs' => $legs->values()];
            })->values(),
            'counts' => ['all' => (clone $all)->count(), 'open' => (clone $all)->where('o', '>', 0)->count(), 'closed' => (clone $all)->where('o', 0)->count()],
            'accounts' => $accounts->values()->map(fn ($a) => $account($a->id)),
            'next' => $more ? $page + 1 : null,
        ];
    }

    /** Close a practice (paper) trade by hand: at the cached quote, else at its entry price. */
    public function closePractice(Request $r, string $position)
    {
        $p = Position::where('id', $position)->where('user_id', $r->user()->id)->first();
        abort_unless($p, 404);
        abort_unless($p->status === 'open', 422, 'This trade is already closed.');
        $paper = DB::table('broker_accounts')->where('id', $p->broker_account_id)->value('connector') === 'paper';
        abort_unless($paper, 422, 'Only practice trades can be closed here. Close real trades in MetaTrader.');

        return ['trade' => $this->closePaper($p)];
    }

    /** The algorithm's half by hand: the engine closes half of what is left of this trade's signal. */
    public function takeHalf(Request $r, string $position, Bus $bus)
    {
        abort_unless(\App\Pipstream\Algorithm::allowed($r->user()), 403);
        $p = Position::where('id', $position)->where('user_id', $r->user()->id)->firstOrFail();
        abort_unless($p->status === 'open', 422, 'This trade is already closed.');
        $n = Position::where('user_id', $p->user_id)->where('broker_account_id', $p->broker_account_id)
            ->where('signal_id', $p->signal_id)->where('status', 'open')->count();
        abort_if($n < 2, 422, 'Only the last part is left. It keeps running until its stop loss or time limit.');
        $strategy = DB::table('copy_rules')->where(['user_id' => $p->user_id, 'channel_id' => $p->channel_id, 'broker_account_id' => $p->broker_account_id,
            'enabled' => true])->whereRaw("limits->>'strategy' is not null")->exists();
        abort_unless($strategy, 422, 'Turn on "Bank half, protect the rest" for this channel first.');
        $bus->publish('user.command', ['command_id' => \App\Pipstream\Ids::new('cmd'), 'user_id' => $p->user_id, 'action' => 'take_half', 'position_id' => $p->id]);
        \App\Models\AuditLog::record($p->user_id, 'take_half_requested', 'position', $p->id);

        return ['ok' => true];
    }

    /** Close every open practice trade (clears out stale test trades). */
    public function closeAllPractice(Request $r)
    {
        $ids = DB::table('broker_accounts')->where('user_id', $r->user()->id)->where('connector', 'paper')->pluck('id');
        $open = Position::where('user_id', $r->user()->id)->where('status', 'open')->whereIn('broker_account_id', $ids)->get();

        return ['closed' => $open->map(fn ($p) => $this->closePaper($p))->values()];
    }

    private function closePaper(Position $p): array
    {
        $prefix = config('pipstream.stream_prefix', 'ps');
        $redis = rescue(fn () => app(Bus::class)->redis()->client(), null, false);
        $quote = $redis ? rescue(fn () => $redis->get("{$prefix}:quote:{$p->symbol}"), null, false) : null;
        $px = is_numeric($quote) ? (float) $quote : (float) $p->open_price;
        $sign = $p->side === 'sell' ? -1 : 1;
        $profit = round(($px - (float) $p->open_price) * $sign * (float) $p->volume * self::contractSize($p->symbol), 2);
        if ($redis) {   // drop the simulated position so the engine stops tracking it
            rescue(function () use ($redis, $prefix, $p, $profit) {
                $redis->hdel("{$prefix}:paper:{$p->broker_account_id}:positions", $p->ticket);
                $redis->incrbyfloat("{$prefix}:paper:{$p->broker_account_id}:balance", $profit);
            }, null, false);
        }
        $p->forceFill(['status' => 'closed', 'closed_at' => now(), 'close_price' => $px,
            'profit' => round((float) $p->profit + $profit, 2)])->save();

        return ['id' => $p->id, 'ticket' => $p->ticket, 'close_price' => $px, 'profit' => $p->profit];
    }

    private static function contractSize(string $symbol): float
    {
        static $sizes = null;
        if ($sizes === null) {
            $sizes = [];
            $file = env('PS_SYMBOLS_FILE') ?: base_path('engine/src/pipstream/services/parser/default_symbols.yaml');
            foreach (@file($file) ?: [] as $line) {
                if (preg_match('/^\s+([A-Z0-9]+):\s*\{.*contract_size:\s*([0-9.]+)/', $line, $m)) {
                    $sizes[$m[1]] = (float) $m[2];
                }
            }
        }
        $s = strtoupper($symbol);
        foreach ($sizes as $canon => $size) {   // broker names add suffixes: XAUUSDm, EURUSD.pro
            if ($s === $canon || str_starts_with($s, $canon)) {
                return $size;
            }
        }

        return 1.0;
    }

    public const ALERTS_PER_PAGE = 20;

    /** The alert feed, newest first, a page at a time (?page=1, 2, ...). */
    /** Inbox filters. Messages (from the team, and notices like the welcome guide) stay unread
     *  until opened; trade alerts are marked read when the list is seen. */
    public const PROBLEM_KINDS = ['trade_failed', 'stops_missing', 'signal_skipped', 'levels_missing', 'ea_offline',
        'tg_disconnected', 'payment_failed', 'plan_ending', 'plan_ended'];

    private static function inboxFilter($q, string $filter)
    {
        $kind = DB::raw("data::jsonb->>'kind'");
        $msg = InboxMessage::KINDS;

        return match ($filter) {
            'messages' => $q->whereIn($kind, $msg),
            'problems' => $q->whereIn($kind, self::PROBLEM_KINDS),
            'trades' => $q->whereNotIn($kind, [...$msg, ...self::PROBLEM_KINDS]),
            default => $q,
        };
    }

    public function alerts(Request $r)
    {
        $per = self::ALERTS_PER_PAGE;
        $filter = in_array($r->query('filter'), ['messages', 'problems', 'trades'], true) ? $r->query('filter') : 'all';
        $list = fn () => self::inboxFilter($r->user()->notifications(), $filter);
        $total = $list()->count();
        $pages = max(1, (int) ceil($total / $per));
        $page = min($pages, max(1, (int) $r->query('page', 1)));
        $unread = fn (string $f) => self::inboxFilter($r->user()->unreadNotifications(), $f)->count();

        return ['alerts' => $list()->offset(($page - 1) * $per)->limit($per)->get()->map(fn ($n) => $n->data + [
            'id' => $n->id, 'read' => $n->read_at !== null, 'at' => $n->created_at]),
            'filter' => $filter, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'unread' => $r->user()->unreadNotifications()->count(),
            'unread_by' => ['messages' => $unread('messages'), 'problems' => $unread('problems'), 'trades' => $unread('trades')]];
    }

    /** Marks read: one item (id), the trade alerts only (scope=alerts, when the list is seen), or everything. */
    public function markRead(Request $r)
    {
        $d = $r->validate(['id' => ['nullable', 'string', 'max:64'], 'scope' => ['nullable', 'in:all,alerts']]);
        $q = $r->user()->unreadNotifications();
        if (! empty($d['id'])) {
            $q->where('id', $d['id']);
        } elseif (($d['scope'] ?? 'all') === 'alerts') {
            $q->whereNotIn(DB::raw("data::jsonb->>'kind'"), InboxMessage::KINDS);
        }
        $q->update(['read_at' => now()]);

        return ['ok' => true, 'unread' => $r->user()->unreadNotifications()->count()];
    }

    /**
     * Operational health for the dashboard, kept apart from trading results: is copying on,
     * are sources connected and posting, are posts being read, are orders going out and being
     * answered, which accounts are affected. Last 24 hours, the customer's own records only.
     * Profit is deliberately not here: a healthy copier can follow a losing strategy.
     */
    public function health(Request $r, KillSwitch $kill, BrokerController $brokers)
    {
        $u = $r->user();
        $since = now()->subDay();
        $subs = DB::table('subscriptions')->join('channels', 'channels.id', '=', 'subscriptions.channel_id')
            ->leftJoin('copy_rules', fn ($j) => $j->on('copy_rules.channel_id', '=', 'channels.id')->on('copy_rules.user_id', '=', 'subscriptions.user_id'))
            ->where('subscriptions.user_id', $u->id)->get(['channels.id', 'channels.title', 'channels.active', 'copy_rules.enabled', 'copy_rules.mode']);
        $ids = $subs->pluck('id');
        $sig = DB::table('signals')->whereIn('channel_id', $ids)->where('created_at', '>=', $since)
            ->selectRaw("channel_id, count(*) n, count(*) filter (where status='parsed') parsed, max(created_at) last")->groupBy('channel_id')->get()->keyBy('channel_id');
        $last = DB::table('signals')->whereIn('channel_id', $ids)->selectRaw('channel_id, max(created_at) at')->groupBy('channel_id')->pluck('at', 'channel_id');
        $intents = DB::table('trade_intents')->where('user_id', $u->id)->where('created_at', '>=', $since)->get(['id', 'broker_account_id', 'expires_at']);
        $orders = DB::table('orders')->where('user_id', $u->id)->where('created_at', '>=', $since)->get(['intent_id', 'status', 'latency_ms', 'broker_account_id']);
        $answered = $orders->pluck('intent_id')->flip();
        $noAnswer = $intents->filter(fn ($i) => ! isset($answered[$i->id]) && $i->expires_at < now()->subSeconds(10));
        $skipped = DB::table('notifications')->where('notifiable_id', $u->id)->where('created_at', '>=', $since)
            ->whereRaw("data->>'kind' = 'signal_skipped'")->count();
        $lat = $orders->where('status', 'executed')->pluck('latency_ms')->filter(fn ($v) => $v !== null)->sort()->values();
        $tg = $u->telegramAccounts()->where('status', 'active')->whereNotNull('session_ciphertext')->exists();
        $global = $kill->isOn();
        $incident = DB::table('system_alerts')->whereNull('resolved_at')->whereNull('user_id')->where('severity', 'error')->exists();

        $accounts = $u->brokerAccounts()->where('enabled', true)->orderBy('created_at')->get()->map(function ($b) use ($brokers, $orders, $noAnswer) {
            $p = $brokers->present($b);
            $kind = $b->connector === 'paper' ? 'practice' : (($p['money']['kind'] ?? null) === 'real' ? 'live' : (($p['money']['kind'] ?? null) === 'demo' ? 'demo' : 'unknown'));

            return ['id' => $b->id, 'label' => $b->label, 'platform' => $p['platform'] ?? ($b->connector === 'paper' ? 'PipStream Practice' : $b->connector),
                'kind' => $kind, 'connected' => (bool) $p['connected'], 'detail' => $p['status']['detail'] ?? null,
                'filled_24h' => $orders->where('broker_account_id', $b->id)->where('status', 'executed')->count(),
                'failed_24h' => $orders->where('broker_account_id', $b->id)->whereIn('status', ['failed', 'rejected'])->count(),
                'no_answer_24h' => $noAnswer->where('broker_account_id', $b->id)->count()];
        });

        $state = match (true) {
            $global => 'paused_by_pipstream',
            (bool) $u->kill_switch => 'paused',
            ! $tg || $subs->isEmpty() => 'not_connected',
            $accounts->contains(fn ($a) => ! $a['connected'] && $a['kind'] !== 'practice') => 'degraded',
            default => 'running',
        };

        return [
            'state' => $state, 'incident' => $incident, 'telegram' => $tg,
            'sources' => $subs->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'copying' => (bool) $c->enabled && $c->mode !== 'shadow',
                'mode' => $c->mode, 'received_24h' => (int) ($sig[$c->id]->n ?? 0), 'parsed_24h' => (int) ($sig[$c->id]->parsed ?? 0),
                'last_post_at' => $last[$c->id] ?? null])->values(),
            'pipeline' => ['received' => (int) $sig->sum('n'), 'parsed' => (int) $sig->sum('parsed'), 'skipped' => $skipped,
                'requests' => $intents->count(), 'filled' => $orders->where('status', 'executed')->count(),
                'failed' => $orders->whereIn('status', ['failed', 'rejected'])->count(), 'no_answer' => $noAnswer->count(),
                'median_ms' => $lat->isEmpty() ? null : (int) $lat[intdiv($lat->count(), 2)],
                'p95_ms' => $lat->count() >= 20 ? (int) $lat[(int) floor(0.95 * ($lat->count() - 1))] : null],
            'accounts' => $accounts->values(),
            'window_hours' => 24,
        ];
    }

    public function pause(Request $r, KillSwitch $kill)
    {
        $on = $r->validate(['on' => ['required', 'boolean']])['on'];
        $kill->set($on, $r->user()->id, $r->user()->id);
        $r->user()->forceFill(['kill_switch' => $on])->save();

        return ['paused' => $on];
    }
}
