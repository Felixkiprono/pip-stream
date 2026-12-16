<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BrokerController;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BrokerAccount;
use App\Models\PlatformSetting;
use App\Pipstream\Visitors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

/**
 * The superadmin's bird's-eye view: who the customers are, how far each got (Telegram,
 * channels, broker, live copying), what they copy, what fails, plans and money.
 * Never returns credentials, Telegram sessions or anything sealed.
 */
class InsightsController extends Controller
{
    public function insights(Request $req)
    {
        $days = (int) ($req->validate(['days' => ['nullable', 'integer', 'in:7,30,90']])['days'] ?? 30);
        $from = now()->startOfDay()->subDays($days - 1);
        $customers = fn () => DB::table('users')->where('role', 'customer');
        $linked = fn ($q) => $q->select('user_id')->from('telegram_accounts')->where('status', 'active')->whereNotNull('session_ciphertext');

        $funnel = [
            ['key' => 'signed_up', 'label' => 'Signed up', 'n' => $customers()->count()],
            ['key' => 'telegram', 'label' => 'Linked Telegram', 'n' => $customers()->whereIn('id', $linked)->count()],
            ['key' => 'following', 'label' => 'Follow a channel', 'n' => $customers()->whereIn('id', fn ($q) => $q->select('user_id')->from('subscriptions'))->count()],
            ['key' => 'broker', 'label' => 'Connected a broker', 'n' => $customers()->whereIn('id', fn ($q) => $q->select('user_id')->from('broker_accounts')->where('connector', '<>', 'paper'))->count()],
            ['key' => 'copied', 'label' => 'Copied a trade', 'n' => $customers()->whereIn('id', fn ($q) => $q->select('user_id')->from('orders')->where('status', 'executed'))->count()],
            ['key' => 'live', 'label' => 'Copying live', 'n' => $customers()->whereIn('id', fn ($q) => $q->select('user_id')->from('copy_rules')->where('enabled', true)->where('mode', 'live'))->count()],
        ];

        $seen = fn ($d) => $customers()->where('last_seen_at', '>=', now()->subDays($d))->count();
        $traders = fn ($since) => DB::table('orders')->where('status', 'executed')->where('created_at', '>=', $since)->distinct()->count('user_id');
        $people = [
            'customers' => $funnel[0]['n'],
            'new' => $customers()->where('created_at', '>=', $from)->count(),
            'seen_1d' => $seen(1), 'seen_7d' => $seen(7), 'seen_30d' => $seen(30),
            'traders_1d' => $traders(now()->subDay()), 'traders_7d' => $traders(now()->subDays(7)), 'traders_window' => $traders($from),
            'suspended' => $customers()->where('status', 'suspended')->count(),
            'paused' => $customers()->where('kill_switch', true)->count(),
            'admins' => DB::table('users')->whereIn('role', \App\Models\User::STAFF_ROLES)->count(),
        ];

        $series = collect(DB::select(<<<'SQL'
            with b as (select generate_series(date_trunc('day', :f::timestamptz), date_trunc('day', now()), interval '1 day') as t)
            select b.t,
              (select count(*) from users where role = 'customer' and date_trunc('day', created_at) = b.t) as signups,
              (select count(distinct user_id) from orders where status = 'executed' and date_trunc('day', created_at) = b.t) as traders,
              (select count(*) from orders where status = 'executed' and date_trunc('day', created_at) = b.t) as fills,
              (select count(*) from orders where status <> 'executed' and date_trunc('day', created_at) = b.t) as failed,
              (select count(*) from signals where status = 'parsed' and date_trunc('day', created_at) = b.t) as signals
            from b order by b.t
            SQL, ['f' => $from->toIso8601String()]))->map(fn ($x) => ['t' => $x->t, 'signups' => (int) $x->signups,
            'traders' => (int) $x->traders, 'fills' => (int) $x->fills, 'failed' => (int) $x->failed, 'signals' => (int) $x->signals]);

        $orders = DB::table('orders')->where('created_at', '>=', $from)
            ->selectRaw("count(*) filter (where status = 'executed') as fills, count(*) filter (where status <> 'executed') as failed,
                count(distinct user_id) as users, percentile_cont(0.5) within group (order by latency_ms) filter (where status = 'executed' and action = 'open') as p50")
            ->first();
        $signals = DB::table('signals')->where('created_at', '>=', $from)
            ->selectRaw("count(*) filter (where status = 'parsed') as parsed, count(*) filter (where status = 'rejected') as rejected")->first();

        $plans = DB::table('users')->leftJoin('billing_subscriptions as b', 'b.user_id', '=', 'users.id')->leftJoin('plans', 'plans.id', '=', 'b.plan_id')
            ->where('users.role', 'customer')
            ->selectRaw("coalesce(b.plan_id, 'none') as plan, coalesce(plans.name, 'No plan') as name, coalesce(b.status, 'none') as status, count(*) as n")
            ->groupByRaw('1, 2, 3')->orderBy('plan')->get()
            ->map(fn ($p) => ['plan' => $p->plan, 'name' => $p->name, 'status' => $p->status, 'n' => (int) $p->n]);

        $paying = DB::table('billing_subscriptions as b')->join('plans', 'plans.id', '=', 'b.plan_id')
            ->where('b.status', 'active')->where('plans.price_cents', '>', 0)->where(fn ($w) => $w->whereNull('b.current_period_end')->orWhere('b.current_period_end', '>', now()))
            ->selectRaw('plans.currency, count(*) as n, sum(plans.price_cents) as cents')->groupBy('plans.currency')->get();
        $paid = fn ($since) => DB::table('invoices')->where('status', 'paid')->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->selectRaw('currency, count(*) as n, sum(amount_cents) as cents, count(distinct user_id) as payers')->groupBy('currency')->get()
            ->map(fn ($r) => ['currency' => strtoupper($r->currency), 'n' => (int) $r->n, 'cents' => (int) $r->cents, 'payers' => (int) $r->payers]);

        $slots = (int) config('pipstream.founding_slots');
        $fills = DB::table('orders')->where('status', 'executed')->selectRaw('user_id, count(*) n')->groupBy('user_id');
        $founding = DB::table('users')->whereNotNull('founding_number')->leftJoinSub($fills, 'f', 'f.user_id', '=', 'users.id')
            ->orderBy('founding_number')
            ->get(['users.id', 'users.name', 'users.email', 'users.founding_number', 'users.created_at', 'users.last_seen_at', 'f.n'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'number' => (int) $u->founding_number,
                'joined' => $u->created_at, 'last_seen' => $u->last_seen_at, 'fills' => (int) ($u->n ?? 0)]);

        $brokers = DB::table('broker_accounts')->selectRaw('connector, count(*) as accounts, count(*) filter (where enabled) as enabled, count(distinct user_id) as owners')
            ->groupBy('connector')->orderByDesc('accounts')->get()
            ->map(fn ($b) => ['connector' => $b->connector, 'accounts' => (int) $b->accounts, 'enabled' => (int) $b->enabled, 'owners' => (int) $b->owners]);
        $modes = DB::table('copy_rules')->where('enabled', true)->selectRaw('mode, count(*) as n, count(distinct user_id) as users')->groupBy('mode')->get()
            ->map(fn ($m) => ['mode' => $m->mode, 'rules' => (int) $m->n, 'users' => (int) $m->users]);

        $failures = DB::table('orders')->where('created_at', '>=', $from)->where('status', '<>', 'executed')
            ->selectRaw("left(coalesce(nullif(error, ''), status), 140) as reason, count(*) as n, count(distinct user_id) as users, max(created_at) as last")
            ->groupBy('reason')->orderByDesc('n')->limit(10)->get()
            ->map(fn ($f) => ['reason' => $f->reason, 'n' => (int) $f->n, 'users' => (int) $f->users, 'last' => $f->last]);
        $byConnector = DB::table('orders')->join('broker_accounts', 'broker_accounts.id', '=', 'orders.broker_account_id')->where('orders.created_at', '>=', $from)
            ->selectRaw("broker_accounts.connector, count(*) filter (where orders.status = 'executed') as fills, count(*) filter (where orders.status <> 'executed') as failed")
            ->groupBy('broker_accounts.connector')->orderByDesc('fills')->get()
            ->map(fn ($c) => ['connector' => $c->connector, 'fills' => (int) $c->fills, 'failed' => (int) $c->failed]);

        $profit = DB::table('positions')->where('closed_at', '>=', $from)->selectRaw('user_id, sum(profit) as p')->groupBy('user_id');
        $top = DB::table('orders')->join('users', 'users.id', '=', 'orders.user_id')->leftJoinSub($profit, 'pr', 'pr.user_id', '=', 'orders.user_id')
            ->where('orders.created_at', '>=', $from)
            ->groupBy('users.id', 'users.email', 'users.name', 'pr.p')
            ->selectRaw("users.id, users.email, users.name, count(*) filter (where orders.status = 'executed') as fills, count(*) filter (where orders.status <> 'executed') as failed, pr.p as profit, max(orders.created_at) as last")
            ->orderByDesc('fills')->limit(10)->get()
            ->map(fn ($u) => ['id' => $u->id, 'email' => $u->email, 'name' => $u->name, 'fills' => (int) $u->fills, 'failed' => (int) $u->failed,
                'profit' => $u->profit !== null ? round((float) $u->profit, 2) : null, 'last' => $u->last]);

        $channels = DB::table('channels')->leftJoin('subscriptions', 'subscriptions.channel_id', '=', 'channels.id')
            ->groupBy('channels.id', 'channels.title', 'channels.active')
            ->selectRaw('channels.id, channels.title, channels.active, count(subscriptions.user_id) as followers')
            ->orderByDesc('followers')->limit(10)->get()
            ->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'active' => (bool) $c->active, 'followers' => (int) $c->followers]);

        return [
            'days' => $days,
            'funnel' => $funnel,
            'people' => $people,
            'series' => $series,
            'window' => ['fills' => (int) $orders->fills, 'failed' => (int) $orders->failed, 'users' => (int) $orders->users,
                'p50' => $orders->p50 !== null ? (int) round($orders->p50) : null,
                'parsed' => (int) $signals->parsed, 'rejected' => (int) $signals->rejected],
            'plans' => $plans,
            'revenue' => ['window' => $paid($from), 'all_time' => $paid(null),
                'paying_now' => $paying->map(fn ($r) => ['currency' => strtoupper($r->currency), 'n' => (int) $r->n, 'cents' => (int) $r->cents])],
            'founding' => ['slots' => $slots, 'taken' => $founding->count(), 'members' => $founding],
            'brokers' => $brokers,
            'modes' => $modes,
            'failures' => $failures,
            'by_connector' => $byConnector,
            'top_customers' => $top,
            'top_channels' => $channels,
        ];
    }

    /**
     * Money over time. A payment buys 30 days (WebhookController), so "MRR" on a day is what was
     * paid in the 30 days up to it, and a customer churns when their paid period ends unrenewed.
     * Lifetime and free plans are never counted as paying.
     */
    public function revenue(Request $req)
    {
        $days = (int) ($req->validate(['days' => ['nullable', 'integer', 'in:7,30,90']])['days'] ?? 30);
        $from = now()->startOfDay()->subDays($days - 1);
        $currency = strtoupper((string) (DB::table('invoices')->where('status', 'paid')->selectRaw('upper(currency) as c, count(*) as n')
            ->groupByRaw('1')->orderByDesc('n')->value('c')
            ?? DB::table('plans')->where('price_cents', '>', 0)->orderBy('price_cents')->value('currency') ?? 'USD'));

        $series = collect(DB::select(<<<'SQL'
            with b as (select generate_series(date_trunc('day', :f::timestamptz), date_trunc('day', now()), interval '1 day') as t),
                 i as (select user_id, amount_cents, created_at from invoices where status = 'paid' and upper(currency) = :c)
            select b.t,
              (select coalesce(sum(amount_cents), 0) from i where created_at >= b.t and created_at < b.t + interval '1 day') as cents,
              (select coalesce(sum(amount_cents), 0) from i where created_at >= b.t + interval '1 day' - interval '30 days' and created_at < b.t + interval '1 day') as mrr,
              (select count(distinct user_id) from i where created_at >= b.t + interval '1 day' - interval '30 days' and created_at < b.t + interval '1 day') as payers
            from b order by b.t
            SQL, ['f' => $from->toIso8601String(), 'c' => $currency]))
            ->map(fn ($x) => ['t' => $x->t, 'cents' => (int) $x->cents, 'mrr' => (int) $x->mrr, 'payers' => (int) $x->payers]);

        // Customers on a paid plan (never lifetime or free), with when their paid time ends.
        $paidSubs = fn () => DB::table('billing_subscriptions as b')->join('plans', 'plans.id', '=', 'b.plan_id')
            ->join('users', 'users.id', '=', 'b.user_id')->where('plans.price_cents', '>', 0)->where('b.plan_id', '<>', 'lifetime');
        $now = $paidSubs()->where('b.status', 'active')->where('b.current_period_end', '>', now())
            ->selectRaw('upper(plans.currency) as currency, count(*) as n, sum(plans.price_cents) as cents')->groupByRaw('1')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'n' => (int) $r->n, 'cents' => (int) $r->cents]);
        $payingNow = (int) $now->sum('n');
        $mrrNow = (int) ($now->firstWhere('currency', $currency)['cents'] ?? 0);

        $paidBefore = fn ($q) => $q->select('user_id')->from('invoices')->where('status', 'paid')->where('created_at', '<', $from);
        $atStart = $paidSubs()->where('b.current_period_end', '>=', $from)->whereIn('b.user_id', $paidBefore)->count();
        $lapsed = $paidSubs()->where('b.current_period_end', '>=', $from)->where('b.current_period_end', '<=', now())
            ->orderByDesc('b.current_period_end')
            ->get(['users.id', 'users.email', 'users.name', 'plans.name as plan', 'b.current_period_end as ended', 'b.status']);
        $churned = $lapsed->whereIn('id', DB::table('invoices')->where('status', 'paid')->where('created_at', '<', $from)->pluck('user_id')->unique()->all())->count();

        $first = DB::table('invoices')->where('status', 'paid')->selectRaw('user_id, min(created_at) as first')->groupBy('user_id');
        $inWindow = DB::table('invoices as i')->joinSub($first, 'f', 'f.user_id', '=', 'i.user_id')->where('i.status', 'paid')->where('i.created_at', '>=', $from)
            ->selectRaw('count(distinct i.user_id) filter (where f.first >= ?) as new_payers, count(*) filter (where i.created_at > f.first) as renewals', [$from])->first();

        $upcoming = $paidSubs()->where('b.status', 'active')->whereBetween('b.current_period_end', [now(), now()->addDays(7)])
            ->orderBy('b.current_period_end')
            ->get(['users.id', 'users.email', 'users.name', 'plans.name as plan', 'plans.price_cents as cents', 'plans.currency', 'b.current_period_end as ends']);

        $failed = DB::table('audit_log')->leftJoin('users', 'users.id', '=', 'audit_log.entity_id')
            ->where('audit_log.action', 'payment_failed')->where('audit_log.at', '>=', $from)->orderByDesc('audit_log.at')
            ->get(['audit_log.entity_id as id', 'users.email', 'users.name', 'audit_log.at']);

        $people = fn ($rows, $extra) => $rows->take(20)->values()->map(fn ($r) => ['id' => $r->id, 'email' => $r->email, 'name' => $r->name] + $extra($r));

        return [
            'days' => $days,
            'currency' => $currency,
            'series' => $series,
            'now' => ['mrr' => $mrrNow, 'paying' => $payingNow, 'arpu' => $payingNow ? intdiv($mrrNow, max(1, (int) ($now->firstWhere('currency', $currency)['n'] ?? 1))) : 0,
                'by_currency' => $now->values()],
            'window' => [
                'cents' => (int) $series->sum('cents'),
                'new_payers' => (int) ($inWindow->new_payers ?? 0),
                'renewals' => (int) ($inWindow->renewals ?? 0),
                'paying_at_start' => $atStart,
                'churned' => $churned,
                'churn_rate' => $atStart ? round(100 * $churned / $atStart, 1) : null,
                'lapsed' => $lapsed->count(),
                'failed_payments' => $failed->count(),
                'failed_payers' => $failed->pluck('id')->unique()->count(),
            ],
            'lifetime' => DB::table('billing_subscriptions')->where('plan_id', 'lifetime')->count(),
            'trialing' => DB::table('billing_subscriptions as b')->join('plans', 'plans.id', '=', 'b.plan_id')->where('plans.price_cents', 0)
                ->where('b.plan_id', '<>', 'lifetime')->count(),
            'upcoming' => $people($upcoming, fn ($r) => ['plan' => $r->plan, 'cents' => (int) $r->cents, 'currency' => strtoupper($r->currency), 'ends' => $r->ends]),
            'lapsed' => $people($lapsed, fn ($r) => ['plan' => $r->plan, 'ended' => $r->ended]),
            'failed' => $people($failed, fn ($r) => ['at' => $r->at]),
        ];
    }

    /** Every broker account across all customers, with its owner and how it is doing. */
    public function brokers(Request $req, BrokerController $present)
    {
        $d = $req->validate(['q' => ['nullable', 'string', 'max:100'], 'connector' => ['nullable', 'string', 'max:40']]);
        $q = BrokerAccount::query()->join('users', 'users.id', '=', 'broker_accounts.user_id')
            ->select('broker_accounts.*', 'users.email as owner_email', 'users.name as owner_name')
            ->orderByDesc('broker_accounts.created_at');
        if ($s = trim($d['q'] ?? '')) {
            $q->where(fn ($w) => $w->where('users.email', 'ilike', "%{$s}%")->orWhere('broker_accounts.label', 'ilike', "%{$s}%")->orWhere('broker_accounts.id', $s));
        }
        if (! empty($d['connector'])) {
            $q->where('broker_accounts.connector', $d['connector']);
        }
        $accounts = $q->limit(300)->get();
        $ids = $accounts->pluck('id');
        $since = now()->subDays(30);
        $ord = DB::table('orders')->whereIn('broker_account_id', $ids)->where('created_at', '>=', $since)
            ->selectRaw("broker_account_id, count(*) filter (where status = 'executed') as fills, count(*) filter (where status <> 'executed') as failed, max(created_at) as last")
            ->groupBy('broker_account_id')->get()->keyBy('broker_account_id');
        $rules = DB::table('copy_rules')->whereIn('broker_account_id', $ids)->where('enabled', true)
            ->selectRaw("broker_account_id, count(*) as n, count(*) filter (where mode = 'live') as live")->groupBy('broker_account_id')->get()->keyBy('broker_account_id');
        $open = DB::table('positions')->whereIn('broker_account_id', $ids)->where('status', 'open')
            ->selectRaw('broker_account_id, count(*) as n')->groupBy('broker_account_id')->pluck('n', 'broker_account_id');

        return [
            'connectors' => DB::table('broker_accounts')->distinct()->orderBy('connector')->pluck('connector'),
            'accounts' => $accounts->map(fn ($a) => $present->present($a) + [
                'owner' => ['id' => $a->user_id, 'email' => $a->owner_email, 'name' => $a->owner_name],
                'since' => $a->created_at,
                'rules' => (int) ($rules[$a->id]->n ?? 0), 'live_rules' => (int) ($rules[$a->id]->live ?? 0),
                'fills_30d' => (int) ($ord[$a->id]->fills ?? 0), 'failed_30d' => (int) ($ord[$a->id]->failed ?? 0),
                'last_order' => $ord[$a->id]->last ?? null, 'open' => (int) ($open[$a->id] ?? 0),
            ]),
        ];
    }

    /** Copy activity across all customers: orders (fills and failures) or positions. */
    public function activity(Request $req)
    {
        $d = $req->validate(['view' => ['nullable', 'in:orders,positions'], 'status' => ['nullable', 'in:executed,failed,rejected,open,closed'],
            'q' => ['nullable', 'string', 'max:100'], 'user' => ['nullable', 'string', 'max:40']]);
        $view = $d['view'] ?? 'orders';
        $titles = DB::table('channels')->pluck('title', 'id');
        $s = trim($d['q'] ?? '');

        if ($view === 'positions') {
            $q = DB::table('positions')->join('users', 'users.id', '=', 'positions.user_id')
                ->join('broker_accounts', 'broker_accounts.id', '=', 'positions.broker_account_id')
                ->orderByDesc('positions.opened_at');
            if (! empty($d['status']) && in_array($d['status'], ['open', 'closed'], true)) {
                $q->where('positions.status', $d['status']);
            }
            if ($s !== '') {
                $q->where(fn ($w) => $w->where('users.email', 'ilike', "%{$s}%")->orWhere('positions.symbol', 'ilike', "%{$s}%"));
            }
            if (! empty($d['user'])) {
                $q->where('positions.user_id', $d['user']);
            }
            $rows = $q->limit(200)->get(['positions.id', 'positions.user_id', 'users.email', 'positions.symbol', 'positions.side', 'positions.volume',
                'positions.open_price', 'positions.close_price', 'positions.sl', 'positions.tp', 'positions.status', 'positions.profit', 'positions.ticket',
                'positions.channel_id', 'positions.opened_at', 'positions.closed_at', 'broker_accounts.connector', 'broker_accounts.label'])
                ->map(fn ($p) => $this->numbers((array) $p, ['volume', 'open_price', 'close_price', 'sl', 'tp', 'profit']) + ['channel' => $titles[$p->channel_id] ?? null]);
        } else {
            $q = DB::table('orders')->join('users', 'users.id', '=', 'orders.user_id')
                ->join('broker_accounts', 'broker_accounts.id', '=', 'orders.broker_account_id')
                ->leftJoin('trade_intents', 'trade_intents.id', '=', 'orders.intent_id')
                ->leftJoin('signals', 'signals.id', '=', 'trade_intents.signal_id')
                ->orderByDesc('orders.created_at');
            if (! empty($d['status'])) {
                $d['status'] === 'failed' ? $q->where('orders.status', '<>', 'executed') : $q->where('orders.status', $d['status']);
            }
            if ($s !== '') {
                $q->where(fn ($w) => $w->where('users.email', 'ilike', "%{$s}%")->orWhere('orders.symbol', 'ilike', "%{$s}%"));
            }
            if (! empty($d['user'])) {
                $q->where('orders.user_id', $d['user']);
            }
            $rows = $q->limit(200)->get(['orders.id', 'orders.user_id', 'users.email', 'orders.action', 'orders.status', 'orders.symbol', 'orders.side',
                'orders.volume', 'orders.price', 'orders.ticket', 'orders.error', 'orders.latency_ms', 'orders.created_at',
                'broker_accounts.connector', 'broker_accounts.label', 'signals.channel_id'])
                ->map(fn ($o) => $this->numbers((array) $o, ['volume', 'price', 'latency_ms']) + ['channel' => $titles[$o->channel_id] ?? null]);
        }

        $day = now()->subDay();

        return [
            'view' => $view,
            'rows' => $rows,
            'summary' => [
                'fills_24h' => DB::table('orders')->where('created_at', '>=', $day)->where('status', 'executed')->count(),
                'failed_24h' => DB::table('orders')->where('created_at', '>=', $day)->where('status', '<>', 'executed')->count(),
                'open' => DB::table('positions')->where('status', 'open')->count(),
                'profit_24h' => round((float) DB::table('positions')->where('closed_at', '>=', $day)->sum('profit'), 2),
            ],
        ];
    }

    /** Landing page visitors: one row per visitor (browser session), with IP, place, device and whether they signed up. */
    public function visitors(Request $req)
    {
        $d = $req->validate([
            'days' => ['nullable', 'integer', 'in:1,7,30,90'], 'q' => ['nullable', 'string', 'max:100'], 'country' => ['nullable', 'string', 'size:2'],
            'source' => ['nullable', 'string', 'max:200'], 'device' => ['nullable', 'in:mobile,tablet,desktop'], 'traffic' => ['nullable', 'in:all,people,hosting'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'in:25,50,100'],
        ]);
        $days = (int) ($d['days'] ?? 7);
        $traffic = $d['traffic'] ?? 'all';
        $from = $days === 1 ? now()->subDay() : now()->startOfDay()->subDays($days - 1);
        $prevFrom = $from->copy()->subSeconds((int) abs(now()->diffInSeconds($from)));
        $re = Visitors::HOSTING;
        // every filter works on single page views, so the charts and the table always agree
        $base = function ($since = null, $until = null) use ($d, $traffic, $from, $re) {
            // the team's own visits (staff accounts, excluded IPs) never count
            $q = Visitors::withoutStaff(DB::table('landing_visits'))->where('landing_visits.created_at', '>=', $since ?? $from);
            if ($until) {
                $q->where('landing_visits.created_at', '<', $until);
            }
            if (! empty($d['country'])) {
                $q->where('landing_visits.country', strtoupper($d['country']));
            }
            if (isset($d['source'])) {
                $d['source'] === 'direct' ? $q->whereNull('landing_visits.referrer_host') : $q->where('landing_visits.referrer_host', $d['source']);
            }
            if (! empty($d['device'])) {
                $q->where('landing_visits.device', $d['device']);
            }
            if ($traffic === 'people') {
                $q->where(fn ($w) => $w->whereNull('landing_visits.org')->orWhereRaw('landing_visits.org !~* ?', [$re]));
            } elseif ($traffic === 'hosting') {
                $q->whereRaw('landing_visits.org ~* ?', [$re]);
            }

            return $q;
        };
        // one row per visitor (browser session): what they did and where they came from
        $per = fn ($since = null, $until = null) => $base($since, $until)->groupBy('landing_visits.visitor_id')->selectRaw("landing_visits.visitor_id,
            count(*) as views, count(distinct landing_visits.path) as pages,
            extract(epoch from max(landing_visits.created_at) - min(landing_visits.created_at)) as secs,
            bool_or(landing_visits.user_id is not null) as su, min(landing_visits.created_at) as first_at,
            (array_agg(landing_visits.ip order by landing_visits.id))[1] as ip,
            (array_agg(landing_visits.country order by landing_visits.id desc) filter (where landing_visits.country is not null))[1] as country,
            (array_agg(landing_visits.city order by landing_visits.id desc) filter (where landing_visits.city is not null))[1] as city,
            (array_agg(landing_visits.org order by landing_visits.id desc) filter (where landing_visits.org is not null))[1] as org,
            (array_agg(landing_visits.device order by landing_visits.id))[1] as device,
            (array_agg(landing_visits.browser order by landing_visits.id))[1] as browser,
            (array_agg(landing_visits.os order by landing_visits.id))[1] as os,
            (array_agg(landing_visits.path order by landing_visits.id))[1] as landing,
            (array_agg(landing_visits.referrer_host order by landing_visits.id) filter (where landing_visits.referrer_host is not null))[1] as src,
            (array_agg(concat_ws(' / ', landing_visits.utm_source, landing_visits.utm_campaign) order by landing_visits.id) filter (where landing_visits.utm_source is not null))[1] as utm");
        $pv = $per();

        $totals = function ($sub) use ($re) {
            $r = DB::query()->fromSub($sub, 'v')->selectRaw("count(*) as visitors, coalesce(sum(views), 0) as views, count(distinct ip) as ips,
                count(*) filter (where su) as signed_up, count(*) filter (where views = 1) as bounces,
                avg(secs) filter (where views > 1) as avg_secs, avg(views) as per_visitor,
                count(*) filter (where org ~* ?) as hosting,
                count(*) filter (where exists (select 1 from landing_visits o where o.ip = v.ip and o.visitor_id <> v.visitor_id and o.created_at < v.first_at - interval '30 minutes')) as returning", [$re])->first();

            return ['visitors' => (int) $r->visitors, 'views' => (int) $r->views, 'ips' => (int) $r->ips, 'signed_up' => (int) $r->signed_up,
                'bounces' => (int) $r->bounces, 'avg_secs' => $r->avg_secs === null ? null : (int) round($r->avg_secs),
                'per_visitor' => $r->per_visitor === null ? null : round((float) $r->per_visitor, 2), 'hosting' => (int) $r->hosting, 'returning' => (int) $r->returning];
        };
        $summary = $totals($pv) + ['all_time' => Visitors::withoutStaff(DB::table('landing_visits'))->distinct()->count('visitor_id')];
        $prev = $totals($per($prevFrom, $from));

        // top lists over visitors, with how many of each signed up
        $group = fn (string $expr, int $n = 8) => DB::query()->fromSub($pv, 'v')->selectRaw("coalesce({$expr}, '') as k, count(*) as n, count(*) filter (where su) as signed")
            ->groupBy('k')->orderByDesc('n')->orderBy('k')->limit($n)->get()->map(fn ($r) => ['key' => $r->k, 'n' => (int) $r->n, 'signed' => (int) $r->signed]);

        $unit = $days === 1 ? 'hour' : 'day';
        $counts = $base()->selectRaw("date_trunc('{$unit}', landing_visits.created_at) as t, count(distinct visitor_id) as visitors, count(*) as views,
            count(distinct visitor_id) filter (where user_id is not null) as signups")->groupBy('t')->get()->keyBy(fn ($r) => (string) $r->t);
        $series = collect(DB::select("select generate_series(date_trunc('{$unit}', ?::timestamptz), date_trunc('{$unit}', now()), interval '1 {$unit}') as t", [$from->toIso8601String()]))
            ->map(function ($x) use ($counts) {
                $c = $counts->get((string) $x->t);

                return ['t' => $x->t, 'visitors' => (int) ($c->visitors ?? 0), 'views' => (int) ($c->views ?? 0), 'signups' => (int) ($c->signups ?? 0)];
            });
        $hours = array_fill(0, 24, 0);
        foreach ($base()->selectRaw("extract(hour from landing_visits.created_at at time zone 'UTC')::int as h, count(distinct visitor_id) as n")->groupBy('h')->get() as $r) {
            $hours[(int) $r->h] = (int) $r->n;
        }
        $pages = $base()->selectRaw("coalesce(landing_visits.path, '/') as k, count(*) as n, count(distinct visitor_id) as visitors")
            ->groupBy('k')->orderByDesc('n')->limit(8)->get()->map(fn ($r) => ['key' => $r->k, 'n' => (int) $r->n, 'visitors' => (int) $r->visitors]);

        // the table: newest visitors first, a page at a time
        $q = $base()->leftJoin('users', 'users.id', '=', 'landing_visits.user_id')
            ->groupBy('landing_visits.visitor_id')
            ->selectRaw("landing_visits.visitor_id,
                (array_agg(landing_visits.ip order by landing_visits.id desc))[1] as ip,
                (array_agg(landing_visits.country order by landing_visits.id desc) filter (where landing_visits.country is not null))[1] as country,
                (array_agg(landing_visits.region order by landing_visits.id desc) filter (where landing_visits.region is not null))[1] as region,
                (array_agg(landing_visits.city order by landing_visits.id desc) filter (where landing_visits.city is not null))[1] as city,
                (array_agg(landing_visits.org order by landing_visits.id desc) filter (where landing_visits.org is not null))[1] as org,
                (array_agg(landing_visits.device order by landing_visits.id))[1] as device,
                (array_agg(landing_visits.browser order by landing_visits.id))[1] as browser,
                (array_agg(landing_visits.os order by landing_visits.id))[1] as os,
                (array_agg(landing_visits.path order by landing_visits.id))[1] as landing,
                (array_agg(landing_visits.referrer_host order by landing_visits.id) filter (where landing_visits.referrer_host is not null))[1] as referrer,
                (array_agg(landing_visits.utm_source order by landing_visits.id) filter (where landing_visits.utm_source is not null))[1] as utm_source,
                (array_agg(landing_visits.utm_campaign order by landing_visits.id) filter (where landing_visits.utm_campaign is not null))[1] as utm_campaign,
                max(users.id) as user_id, max(users.email) as email,
                count(*) as views, count(distinct landing_visits.path) as pages, count(distinct landing_visits.ip) as ips,
                min(landing_visits.created_at) as first_seen, max(landing_visits.created_at) as last_seen");
        if ($s = trim($d['q'] ?? '')) {
            $q->havingRaw('bool_or(landing_visits.ip ilike ? or landing_visits.city ilike ? or landing_visits.org ilike ? or landing_visits.referrer_host ilike ? or landing_visits.path ilike ? or users.email ilike ?)', array_fill(0, 6, "%{$s}%"));
        }
        $total = DB::query()->fromSub($q, 'x')->count();
        $perPage = (int) ($d['per_page'] ?? 50);
        $page = min((int) ($d['page'] ?? 1), max(1, (int) ceil($total / $perPage)));
        $rows = $q->orderByDesc('last_seen')->orderBy('landing_visits.visitor_id')->offset(($page - 1) * $perPage)->limit($perPage)->get()
            ->map(fn ($r) => array_merge((array) $r, ['views' => (int) $r->views, 'pages' => (int) $r->pages, 'ips' => (int) $r->ips, 'hosting' => Visitors::isHosting($r->org)]));

        return [
            'days' => $days,
            'traffic' => $traffic,
            'summary' => $summary,
            'previous' => $prev,
            'series' => $series,
            'unit' => $unit,
            'hours' => $hours,
            'countries' => $group('country', 10),
            'cities' => $group("case when city is null then null else concat(city, '|', coalesce(country, '')) end", 8),
            'referrers' => $group('src', 8),
            'campaigns' => $group('utm', 8),
            'landing' => $group('landing', 8),
            'pages' => $pages,
            'devices' => $group('device', 3),
            'browsers' => $group('browser', 6),
            'os' => $group('os', 6),
            'networks' => $group('org', 8)->map(fn ($r) => $r + ['hosting' => Visitors::isHosting($r['key'])]),
            'geo' => ['provider' => config('pipstream.geo_provider') ?: null, 'token' => (bool) config('pipstream.ipinfo_token')],
            'page' => $page, 'per_page' => $perPage, 'total' => $total,
            'rows' => $rows,
            'exclusions' => $this->exclusionState($req),
        ];
    }

    /** Admin → Visitors: what is left out of the stats, and whether this browser is. */
    public function exclusions(Request $req)
    {
        return $this->exclusionState($req);
    }

    /** Replace the excluded IP list (IPs or CIDR ranges). */
    public function saveExclusions(Request $req)
    {
        $d = $req->validate(['ips' => ['present', 'array', 'max:50'], 'ips.*' => ['nullable', 'string', 'max:60']]);
        $ips = array_values(array_unique(array_filter(array_map('trim', $d['ips']), fn ($v) => $v !== '')));
        $bad = array_values(array_filter($ips, fn ($v) => ! Visitors::validIpOrRange($v)));
        if ($bad) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ips' => 'Not an IP address or range: '.implode(', ', $bad)]);
        }
        $before = Visitors::excludedIps();
        PlatformSetting::write(Visitors::SETTING, $ips ? ['ips' => $ips] : null);
        AuditLog::record($req->user()->id, 'visitor_exclusions_updated', 'platform_setting', Visitors::SETTING,
            ['added' => array_values(array_diff($ips, $before)), 'removed' => array_values(array_diff($before, $ips))]);

        return $this->exclusionState($req, $ips);
    }

    /** "Don't count this browser" on (sets a long-lived cookie) or off. */
    public function browserExclusion(Request $req)
    {
        $on = (bool) $req->validate(['excluded' => ['required', 'boolean']])['excluded'];
        AuditLog::record($req->user()->id, $on ? 'visitor_browser_excluded' : 'visitor_browser_included', 'platform_setting', Visitors::SETTING);

        return response()->json(['browser' => $on] + array_diff_key($this->exclusionState($req), ['browser' => 1]))
            ->withCookie($on ? Visitors::noTrackCookie() : Cookie::forget(Visitors::NO_TRACK_COOKIE));
    }

    private function exclusionState(Request $req, ?array $ips = null): array
    {
        $ips ??= Visitors::excludedIps();

        return ['ips' => $ips, 'your_ip' => $req->ip(), 'your_ip_excluded' => Visitors::ipExcluded($req->ip()),
            'browser' => Visitors::browserExcluded($req),
            'staff' => DB::table('users')->whereIn('role', \App\Models\User::STAFF_ROLES)->count()];
    }

    /** Postgres doubles can arrive as strings: send numbers. */
    private function numbers(array $row, array $keys): array
    {
        foreach ($keys as $k) {
            $row[$k] = $row[$k] === null ? null : +$row[$k];
        }

        return $row;
    }
}
