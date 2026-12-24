<?php

namespace App\Pipstream;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The superadmin's member activity report: how much each customer uses PipStream, how far their setup
 * got, what was copied for them and what went wrong, plus a plain-words timeline for one customer.
 * Everything is read from records that already exist (audit log, sign-ins, orders, positions, alerts,
 * feedback) and member_visits. Never returns credentials.
 *
 * One signal can open several positions (one per take profit); they count as one trade here.
 */
class MemberActivity
{
    public const SHOW = ['all', 'app', 'trades', 'problems'];

    /** The setup in order; the first missing step is where a member is stuck. */
    private const STEPS = [
        'telegram' => 'Connect Telegram', 'channel' => 'Follow a channel', 'trade' => 'First trade copied', 'metatrader' => 'Connect MetaTrader',
    ];

    private const TRADE = "p.broker_account_id || ':' || p.channel_id || ':' || p.source_message_id";

    /** Midnight in the reader's time zone, $days - 1 days ago (1 = today). */
    public static function from(int $days, string $tz): CarbonImmutable
    {
        return CarbonImmutable::now($tz)->startOfDay()->subDays($days - 1)->utc();
    }

    /** One row per customer. $only limits it to one of them. */
    public static function rows(CarbonImmutable $from, string $tz, ?string $search = null, ?string $only = null): Collection
    {
        $users = DB::table('users')->where('role', 'customer')
            ->when($only, fn ($q) => $q->where('id', $only))
            ->when($search, function ($q, $s) {
                $like = '%'.addcslashes($s, '%_\\').'%';
                $q->where(fn ($w) => $w->where('email', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('id', $s));
            })
            ->get(['id', 'name', 'email', 'status', 'kill_switch', 'founding_number', 'created_at', 'last_seen_at']);
        $ids = $users->pluck('id');
        $by = fn ($q) => $q->whereIn('user_id', $ids)->groupBy('user_id')->get()->keyBy('user_id');

        $visits = $by(DB::table('member_visits')->where('last_at', '>=', $from)
            ->selectRaw('user_id, count(*) n, count(distinct (started_at at time zone ?)::date) days,
                sum(extract(epoch from last_at - started_at)) / 60 minutes, bool_or(estimated) estimated', [$tz]));
        $tg = $by(DB::table('telegram_accounts')->whereNotNull('session_ciphertext')
            ->selectRaw("user_id, min(created_at) since, bool_or(status = 'active') linked"));
        $subs = $by(DB::table('subscriptions')->selectRaw('user_id, count(*) n, min(created_at) since'));
        $mt = $by(DB::table('broker_accounts')->where('connector', '<>', 'paper')->where('enabled', true)->selectRaw('user_id, min(created_at) since'));
        $first = $by(DB::table('orders')->where('status', 'executed')->where('action', 'open')->selectRaw('user_id, min(created_at) since'));
        $live = $by(DB::table('copy_rules')->where('enabled', true)->where('mode', 'live')->selectRaw('user_id, count(*) n'));
        $orders = $by(DB::table('orders')->where('created_at', '>=', $from)->where('status', '<>', 'executed')
            ->selectRaw('user_id, count(*) failed'));
        $signals = DB::table('subscriptions as s')->join('signals as g', 'g.channel_id', '=', 's.channel_id')->whereIn('s.user_id', $ids)
            ->where('g.status', 'parsed')->where('g.kind', 'open')->where('g.edit_version', 0)->where('g.created_at', '>=', $from)
            ->whereColumn('g.created_at', '>=', 's.created_at')
            ->groupBy('s.user_id')->selectRaw('s.user_id, count(*) n')->pluck('n', 'user_id');
        $trades = DB::table('positions as p')->join('broker_accounts as b', 'b.id', '=', 'p.broker_account_id')->whereIn('p.user_id', $ids)
            ->groupBy('p.user_id')->selectRaw('p.user_id, count(distinct '.self::TRADE.') filter (where p.opened_at >= ?) opened,
                count(distinct '.self::TRADE.") filter (where p.status = 'open') open,
                sum(p.profit) filter (where p.closed_at >= ? and b.connector = 'paper') practice,
                sum(p.profit) filter (where p.closed_at >= ? and b.connector <> 'paper') metatrader", [$from, $from, $from])
            ->get()->keyBy('user_id');
        $skips = self::skips($from)->whereIn('notifiable_id', $ids)->groupBy('notifiable_id')
            ->selectRaw('notifiable_id, count(*) n')->pluck('n', 'notifiable_id');
        $feedback = $by(DB::table('feedback')->where('created_at', '>=', $from)
            ->selectRaw("user_id, count(*) n, count(*) filter (where kind = 'problem') problems"));

        return $users->map(function ($u) use ($visits, $tg, $subs, $mt, $first, $live, $orders, $signals, $trades, $skips, $feedback, $from) {
            $id = $u->id;
            $done = ['telegram' => $tg[$id]->since ?? null, 'channel' => $subs[$id]->since ?? null,
                'trade' => $first[$id]->since ?? null, 'metatrader' => $mt[$id]->since ?? null];
            $lost = isset($tg[$id]) && ! $tg[$id]->linked; // linked once, not now
            $next = collect(self::STEPS)->first(fn ($label, $key) => $done[$key] === null);
            $t = $trades[$id] ?? null;
            $problems = (int) ($feedback[$id]->problems ?? 0);

            return [
                'id' => $id, 'name' => $u->name, 'email' => $u->email, 'founding' => $u->founding_number,
                'suspended' => $u->status === 'suspended', 'paused' => (bool) $u->kill_switch,
                'joined' => $u->created_at, 'last_seen' => $u->last_seen_at,
                'seen' => $u->last_seen_at !== null && CarbonImmutable::parse($u->last_seen_at)->gte($from),
                'days' => (int) ($visits[$id]->days ?? 0), 'visits' => (int) ($visits[$id]->n ?? 0),
                'minutes' => (int) round((float) ($visits[$id]->minutes ?? 0)), 'estimated' => (bool) ($visits[$id]->estimated ?? false),
                'steps' => collect(self::STEPS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'at' => $done[$key]])->values()->all(),
                'next_step' => $lost ? 'Reconnect Telegram' : $next, 'telegram_lost' => $lost,
                'channels' => (int) ($subs[$id]->n ?? 0), 'live' => isset($live[$id]),
                'signals' => (int) ($signals[$id] ?? 0),
                'trades' => (int) ($t->opened ?? 0), 'open' => (int) ($t->open ?? 0),
                'practice' => $t?->practice !== null ? round((float) $t->practice, 2) : null,
                'metatrader' => $t?->metatrader !== null ? round((float) $t->metatrader, 2) : null,
                'failed' => $failed = (int) ($orders[$id]->failed ?? 0), 'skipped' => (int) ($skips[$id] ?? 0),
                'feedback' => (int) ($feedback[$id]->n ?? 0), 'reported' => $problems,
                'has_problem' => $failed > 0 || $problems > 0 || $lost,
            ];
        })->sortByDesc(fn ($r) => [$r['last_seen'] ?? '', $r['joined']])->values();
    }

    /** The extra detail of one member's page: each day, and why trades failed or were skipped. */
    public static function detail(User $u, CarbonImmutable $from, string $tz): array
    {
        $days = collect(DB::select(<<<'SQL'
            with d as (select generate_series(cast(:f as date), (now() at time zone :z1)::date, interval '1 day')::date as day),
                 v as (select (started_at at time zone :z2)::date as day, count(*) n, sum(extract(epoch from last_at - started_at)) / 60 m
                       from member_visits where user_id = :u1 and last_at >= :w1 group by 1),
                 t as (select (opened_at at time zone :z3)::date as day, count(distinct (broker_account_id, channel_id, source_message_id)) n
                       from positions where user_id = :u2 and opened_at >= :w2 group by 1),
                 o as (select (created_at at time zone :z4)::date as day, count(*) n
                       from orders where user_id = :u3 and created_at >= :w3 and status <> 'executed' group by 1)
            select d.day::text as day, coalesce(v.n, 0) visits, coalesce(v.m, 0) minutes, coalesce(t.n, 0) trades, coalesce(o.n, 0) failed
            from d left join v using (day) left join t using (day) left join o using (day) order by d.day
            SQL, ['f' => $from->setTimezone($tz)->toDateString(), 'z1' => $tz, 'z2' => $tz, 'z3' => $tz, 'z4' => $tz,
            'u1' => $u->id, 'u2' => $u->id, 'u3' => $u->id, 'w1' => $from, 'w2' => $from, 'w3' => $from]))
            ->map(fn ($d) => ['day' => $d->day, 'visits' => (int) $d->visits, 'minutes' => (int) round($d->minutes),
                'trades' => (int) $d->trades, 'failed' => (int) $d->failed]);

        $failures = DB::table('orders')->where('user_id', $u->id)->where('created_at', '>=', $from)->where('status', '<>', 'executed')
            ->selectRaw("left(coalesce(nullif(error, ''), status), 140) reason, count(*) n")->groupBy('reason')->orderByDesc('n')->limit(5)->get()
            ->map(fn ($f) => ['reason' => $f->reason, 'n' => (int) $f->n]);
        $skipped = self::skips($from)->where('notifiable_id', $u->id)
            ->selectRaw("coalesce(data->>'limit', 'other') lim, count(*) n")->groupBy('lim')->orderByDesc('n')->limit(5)->get()
            ->map(fn ($s) => ['reason' => self::skipReason($s->lim), 'n' => (int) $s->n]);
        $channels = DB::table('subscriptions as s')->join('channels as c', 'c.id', '=', 's.channel_id')
            ->leftJoin('copy_rules as r', fn ($j) => $j->on('r.channel_id', '=', 's.channel_id')->on('r.user_id', '=', 's.user_id'))
            ->where('s.user_id', $u->id)->orderBy('c.title')->get(['c.id', 'c.title', 'r.mode', 'r.enabled'])
            ->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'copying' => $c->enabled ? $c->mode : 'off']);

        return ['days' => $days, 'failures' => $failures, 'skips' => $skipped, 'channel_list' => $channels];
    }

    /**
     * What happened, newest first, in plain words. $before (an entry's `at`) reads the next page.
     *
     * @return array{entries: list<array{at: string, group: string, tone: string, title: string, note: ?string}>, more: bool}
     */
    public static function timeline(User $u, CarbonImmutable $from, string $show = 'all', ?string $before = null, int $limit = 50): array
    {
        $app = in_array($show, ['all', 'app'], true);
        $trades = in_array($show, ['all', 'trades'], true);
        $problems = $show === 'problems';
        $all = collect();
        $utc = fn (string $c) => "to_char(({$c}) at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') as ts";
        // newest rows of one source inside the window; $col may be an aggregate (then it goes in HAVING)
        $page = function ($q, string $col, bool $grouped = false) use ($from, $before, $limit, $utc) {
            $on = $grouped ? 'havingRaw' : 'whereRaw';
            $q->selectRaw($utc($col))->{$on}("{$col} >= ?", [$from]);
            if ($before) {
                $q->{$on}("{$col} < ?::timestamptz", [$before]);
            }

            return $q->orderByRaw("{$col} desc")->limit($limit * 2)->get();
        };
        $add = function (string $at, string $group, string $title, ?string $note = null, string $tone = 'neutral') use ($all) {
            $all->push(['at' => $at, 'group' => $group, 'tone' => $tone, 'title' => $title, 'note' => $note ?: null]);
        };
        $titles = DB::table('channels')->pluck('title', 'id');
        $brokers = DB::table('broker_accounts')->where('user_id', $u->id)->get(['id', 'label', 'connector'])->keyBy('id');
        $account = fn ($id) => ! isset($brokers[$id]) ? null : ($brokers[$id]->connector === 'paper' ? 'Practice' : ($brokers[$id]->label ?: 'MetaTrader'));
        $join = fn (...$parts) => implode(' · ', array_filter($parts));

        if ($app) {
            foreach ($page(DB::table('member_visits')->where('user_id', $u->id)->select('estimated')
                ->selectRaw('extract(epoch from last_at - started_at) / 60 as minutes'), 'started_at') as $v) {
                $m = (int) round($v->minutes);
                $add($v->ts, 'app', 'Opened PipStream', $v->estimated ? 'worked out from sign-ins and actions' : ($m < 5 ? 'under 5 minutes' : 'for about '.self::duration($m)));
            }
        }
        if ($app || $problems) {
            foreach ($page(DB::table('login_attempts')->where('user_id', $u->id)->select('outcome', 'browser', 'os', 'city', 'country')
                ->when($problems, fn ($q) => $q->whereNotIn('outcome', ['success', 'challenged'])), 'created_at') as $a) {
                $ok = $a->outcome === 'success';
                $add($a->ts, $ok || $a->outcome === 'challenged' ? 'app' : 'problems', match ($a->outcome) {
                    'success' => 'Signed in', 'challenged' => 'Asked for a sign-in code', 'failed' => 'Wrong password',
                    'code_failed' => 'Wrong sign-in code', 'blocked' => 'Sign-in blocked', default => 'Sign-in: '.$a->outcome,
                }, $join(trim($a->browser.' on '.$a->os, ' on'), implode(', ', array_filter([$a->city, $a->country]))),
                    $ok || $a->outcome === 'challenged' ? 'neutral' : 'warn');
            }
            foreach ($page(DB::table('audit_log')->where('subject_user_id', $u->id)
                ->whereNotIn('action', ['admin_viewed_customer', 'member_report_viewed', 'member_timeline_exported'])
                ->select('actor', 'action', 'entity', 'entity_id', 'outcome', 'reason')
                ->when($problems, fn ($q) => $q->whereIn('outcome', ['failure', 'denied'])), 'at') as $e) {
                $bad = in_array($e->outcome, ['failure', 'denied'], true);
                $about = match ($e->entity) {
                    'channel' => $titles[$e->entity_id] ?? null, 'broker_account' => $account($e->entity_id), default => null,
                };
                $by = $e->actor === $u->id || in_array($e->actor, ['laravel', 'engine'], true) ? null : (str_starts_with($e->actor, 'usr_') ? 'by the PipStream team' : 'by '.$e->actor);
                $add($e->ts, $bad ? 'problems' : 'app', self::action($e->action).($bad ? ' (failed)' : ''), $join($about, $by, $e->reason), $bad ? 'warn' : 'neutral');
            }
            foreach ($page(DB::table('feedback')->where('user_id', $u->id)->select('kind', 'message', 'status')
                ->when($problems, fn ($q) => $q->where('kind', 'problem')), 'created_at') as $f) {
                $add($f->ts, $f->kind === 'problem' ? 'problems' : 'app', match ($f->kind) {
                    'problem' => 'Reported a problem', 'praise' => 'Sent praise', default => 'Sent an idea',
                }, $join('“'.mb_strimwidth($f->message, 0, 200, '…').'”', str_replace('_', ' ', $f->status)), $f->kind === 'problem' ? 'warn' : 'neutral');
            }
        }
        if ($app) {
            foreach ($page(DB::table('bot_messages')->where('user_id', $u->id)->where('direction', 'in')->select('text'), 'created_at') as $m) {
                $add($m->ts, 'app', 'Wrote to support on Telegram', '“'.mb_strimwidth($m->text, 0, 200, '…').'”');
            }
            // the app saves a sheet in several steps: one entry per channel and minute
            foreach ($page(DB::table('copy_rule_versions as v')->where('v.user_id', $u->id)
                ->groupByRaw("v.settings->>'channel_id', date_trunc('minute', v.valid_from)")->selectRaw("v.settings->>'channel_id' as channel_id"), 'max(v.valid_from)', true) as $v) {
                $add($v->ts, 'app', 'Copy settings saved', $titles[$v->channel_id] ?? null);
            }
        }
        if ($trades) {
            foreach ($page(DB::table('positions')->where('user_id', $u->id)->groupBy('broker_account_id', 'channel_id', 'source_message_id', 'symbol', 'side')
                ->select('broker_account_id', 'channel_id', 'symbol', 'side')->selectRaw('sum(volume) as volume, count(*) as n'), 'min(opened_at)', true) as $p) {
                $add($p->ts, 'trades', 'Opened '.strtoupper((string) $p->side).' '.$p->symbol, $join(round((float) $p->volume, 4).' lots', $p->n > 1 ? $p->n.' positions' : null,
                    $titles[$p->channel_id] ?? null, $account($p->broker_account_id)));
            }
            foreach ($page(DB::table('positions')->where('user_id', $u->id)->where('status', 'closed')
                ->groupByRaw("broker_account_id, channel_id, source_message_id, symbol, side, date_trunc('minute', closed_at)")
                ->select('broker_account_id', 'channel_id', 'symbol', 'side')->selectRaw('sum(profit) as profit'), 'max(closed_at)', true) as $p) {
                $r = $p->profit === null ? null : round((float) $p->profit, 2);
                $add($p->ts, 'trades', 'Closed '.strtoupper((string) $p->side).' '.$p->symbol.($r === null ? '' : ' '.($r > 0 ? '+' : ($r < 0 ? '−' : '')).number_format(abs($r), 2)),
                    $join($titles[$p->channel_id] ?? null, $account($p->broker_account_id)), $r > 0 ? 'up' : ($r < 0 ? 'down' : 'neutral'));
            }
        }
        if ($trades || $problems) {
            foreach ($page(DB::table('orders')->where('user_id', $u->id)->where('status', '<>', 'executed')
                ->select('action', 'symbol', 'side', 'error', 'status', 'broker_account_id'), 'created_at') as $o) {
                $add($o->ts, 'problems', trim('Order failed: '.str_replace('_', ' ', $o->action).' '.strtoupper((string) $o->side).' '.$o->symbol),
                    $join($o->error ?: $o->status, $account($o->broker_account_id)), 'down');
            }
            foreach ($page(self::skips()->where('notifiable_id', $u->id)
                ->selectRaw("coalesce(data->>'limit', 'other') as lim, data->>'channel_id' as channel_id"), "(created_at at time zone 'UTC')") as $s) {
                $add($s->ts, 'problems', 'Signal not copied', $join(self::skipReason($s->lim), $titles[$s->channel_id] ?? null), 'warn');
            }
        }

        $all = $all->sortByDesc('at')->values();
        $cut = $all->get($limit - 1)['at'] ?? null;
        // never split entries with the same time over two pages: the next page starts strictly before
        $entries = $cut === null ? $all : $all->filter(fn ($e) => $e['at'] >= $cut)->values();

        return ['entries' => $entries->all(), 'more' => $entries->count() < $all->count()];
    }

    public static function duration(int $minutes): string
    {
        return $minutes < 60 ? "{$minutes} min" : intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : '');
    }

    /** Signals that were read but not copied for a customer. Follow-ups with nothing to change are not skips. */
    private static function skips(?CarbonImmutable $from = null)
    {
        return DB::table('notifications')->whereRaw("data->>'kind' = 'signal_skipped'")
            ->whereRaw("coalesce(data->>'title', 'Signal skipped') = 'Signal skipped'")->whereRaw("coalesce(data->>'limit', '') <> 'no_open_positions'")
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from));
    }

    /** ChannelTest::limit speaks to the customer ("your plan has ended"); here it is about them. */
    private static function skipReason(string $limit): string
    {
        return ucfirst(strtr(ChannelTest::limit($limit), ['you have' => 'they have', 'you reached' => 'they reached', 'your' => 'their', ' ()' => '']));
    }

    private static function action(string $a): string
    {
        return match ($a) {
            'user_registered' => 'Signed up', 'email_verified' => 'Confirmed their email', 'legal_accepted' => 'Accepted the terms',
            'telegram_test' => 'Tested Telegram', 'channel_followed' => 'Followed a channel', 'channel_unfollowed' => 'Unfollowed a channel',
            'channel_test' => 'Tested a channel', 'channel_test_place' => 'Tested a channel with a trade',
            'broker_added' => 'Added a broker account', 'broker_relinked' => 'Connected MetaTrader again', 'broker_removed' => 'Removed a broker account',
            'broker_test' => 'Tested their broker', 'broker_test_order' => 'Sent a test order', 'ea_key_rotated' => 'Made a new MetaTrader key',
            'live_confirm' => 'Confirmed real-money copying', 'copy_account_switched' => 'Switched the account trades go to',
            'kill_switch_on', 'copying_paused' => 'Copying paused', 'kill_switch_off', 'copying_resumed' => 'Copying resumed',
            'rule_enabled' => 'Turned a channel on', 'rule_disabled' => 'Turned a channel off', 'rule_style' => 'Changed copy style',
            'take_half_requested' => 'Took half profit by hand', 'close_all_requested' => 'Asked to close all trades',
            'bot_linked' => 'Connected the Telegram bot', 'bot_unlinked' => 'Disconnected the Telegram bot',
            'google_linked' => 'Connected Google sign-in', 'google_unlinked' => 'Removed Google sign-in',
            'password_changed' => 'Changed their password', 'password_reset' => 'Reset their password',
            'email_change_requested' => 'Asked to change email', 'email_changed' => 'Changed their email',
            'two_factor_enabled' => 'Turned on 2-step sign-in', 'two_factor_disabled' => 'Turned off 2-step sign-in',
            'session_revoked', 'sessions_revoked', 'signed_out_everywhere', 'admin_sessions_revoked' => 'Signed out other devices',
            'history_exported' => 'Downloaded their history', 'history_replayed' => 'Replayed a past signal',
            'access_requested' => 'Asked for early access', 'access_withdrawn' => 'Withdrew the early access request',
            'hosting_requested' => 'Asked for hosted MetaTrader', 'hosting_withdrawn' => 'Withdrew the hosting request',
            'founding_member' => 'Became a founding member', 'lifetime_granted' => 'Got lifetime access',
            'trial_granted' => 'Trial given', 'trial_extended' => 'Trial extended', 'trial_revoked' => 'Trial ended early', 'subscription_expired' => 'Plan ended',
            'user_suspended' => 'Account suspended', 'user_active' => 'Account reactivated',
            'user_algorithm_on' => 'Algorithm allowed', 'user_algorithm_off' => 'Algorithm turned off', 'admin_ea_ping' => 'MetaTrader pinged',
            'bot_message_sent' => 'Got a message on Telegram', 'feedback_updated' => 'Feedback answered or updated',
            default => ucfirst(str_replace('_', ' ', $a)),
        };
    }
}
