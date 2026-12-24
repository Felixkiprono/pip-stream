<?php

namespace App\Http\Controllers\Admin;

use App\Pipstream\IgnoredPost;
use App\Pipstream\ChannelTest;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillingSubscription;
use App\Models\Channel;
use App\Models\ParserProfile;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Pipstream\Accounts;
use App\Pipstream\Billing\BillingService;
use App\Pipstream\Billing\Entitlements;
use App\Pipstream\Bot\BotSettings;
use App\Pipstream\Bus;
use App\Pipstream\EaPing;
use App\Pipstream\EngineHealth;
use App\Pipstream\KillSwitch;
use App\Pipstream\MailSettings;
use App\Pipstream\PublicUrl;
use App\Pipstream\Security\LoginSessions;
use App\Pipstream\TelegramLink;
use App\Pipstream\Watchdog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Throwable;

class AdminController extends Controller
{
    public function overview(Bus $bus, KillSwitch $kill)
    {
        $r = $bus->redis()->client();
        $p = config('pipstream.stream_prefix');
        $workers = [];
        foreach (['intake', 'risk', 'executor'] as $w) {
            $beat = $r->get("{$p}:health:{$w}");
            $workers[] = ['name' => $w, 'last_beat' => $beat ? (float) $beat : null,
                'healthy' => $beat && microtime(true) - (float) $beat < 30];
        }
        $day = now()->subDay();

        return [
            'global_pause' => $kill->isOn(null),
            'workers' => $workers,
            'counts' => [
                'users' => User::count(),
                'channels' => Channel::where('active', true)->count(),
                'telegram_linked' => DB::table('telegram_accounts')->where('status', 'active')->whereNotNull('session_ciphertext')->count(),
                'signals_24h' => DB::table('signals')->where('created_at', '>=', $day)->where('status', 'parsed')->count(),
                'rejected_24h' => DB::table('signals')->where('created_at', '>=', $day)->where('status', 'rejected')->count(),
                'orders_24h' => DB::table('orders')->where('created_at', '>=', $day)->where('status', 'executed')->count(),
                'failed_24h' => DB::table('orders')->where('created_at', '>=', $day)->where('status', 'failed')->count(),
            ],
            'latency_ms_p50' => DB::table('orders')->where('created_at', '>=', $day)->where('action', 'open')
                ->selectRaw('percentile_cont(0.5) within group (order by latency_ms) as p')->value('p'),
        ];
    }

    /**
     * The Overview dashboard: trends with deltas vs the previous period, the signal → trade
     * pipeline, latency, top channels, plan mix and a live activity feed.
     */
    public function dashboard(Request $req, Bus $bus, KillSwitch $kill)
    {
        $days = (int) ($req->validate(['days' => ['nullable', 'integer', 'in:1,7,14,30']])['days'] ?? 7);
        $from = $days === 1 ? now()->subDay() : now()->startOfDay()->subDays($days - 1);
        $prev = $from->copy()->subSeconds(now()->diffInSeconds($from));
        $bucket = $days === 1 ? 'hour' : 'day';

        $series = collect(DB::select(<<<SQL
            with b as (select generate_series(date_trunc('{$bucket}', :f1::timestamptz), now(), interval '1 {$bucket}') as t)
            select b.t,
              (select count(*) from signals where status = 'parsed' and date_trunc('{$bucket}', created_at) = b.t) as signals,
              (select count(*) from signals where status = 'rejected' and date_trunc('{$bucket}', created_at) = b.t) as rejected,
              (select count(*) from orders where status = 'executed' and date_trunc('{$bucket}', created_at) = b.t) as executed,
              (select count(*) from orders where status <> 'executed' and date_trunc('{$bucket}', created_at) = b.t) as failed,
              (select count(*) from users where date_trunc('{$bucket}', created_at) = b.t) as signups,
              (select percentile_cont(0.5) within group (order by latency_ms) from orders
                 where status = 'executed' and action = 'open' and date_trunc('{$bucket}', created_at) = b.t) as p50
            from b order by b.t
            SQL, ['f1' => $from->toIso8601String()]))->map(fn ($x) => [
            't' => $x->t, 'signals' => (int) $x->signals, 'rejected' => (int) $x->rejected, 'executed' => (int) $x->executed,
            'failed' => (int) $x->failed, 'signups' => (int) $x->signups, 'p50' => $x->p50 !== null ? (int) round($x->p50) : null]);

        $window = function ($a, $b) {
            $q = fn ($t) => DB::table($t)->where('created_at', '>=', $a)->where('created_at', '<', $b);

            return [
                'signals' => $q('signals')->where('status', 'parsed')->count(),
                'rejected' => $q('signals')->where('status', 'rejected')->count(),
                'intents' => $q('trade_intents')->count(),
                'executed' => $q('orders')->where('status', 'executed')->count(),
                'failed' => $q('orders')->where('status', '<>', 'executed')->count(),
                'signups' => $q('users')->count(),
                'active' => DB::table('positions')->where('opened_at', '>=', $a)->where('opened_at', '<', $b)->distinct()->count('user_id'),
                'p50' => ($v = $q('orders')->where('status', 'executed')->where('action', 'open')
                    ->selectRaw('percentile_cont(0.5) within group (order by latency_ms) as p')->value('p')) !== null ? (int) round($v) : null,
            ];
        };
        $now = $window($from, now()->addSecond());
        $before = $window($prev, $from);

        $lat = DB::table('orders')->where('created_at', '>=', $from)->where('status', 'executed')->whereNotNull('latency_ms')
            ->selectRaw(<<<'SQL'
                count(*) filter (where latency_ms < 100) as a, count(*) filter (where latency_ms >= 100 and latency_ms < 250) as b,
                count(*) filter (where latency_ms >= 250 and latency_ms < 500) as c, count(*) filter (where latency_ms >= 500 and latency_ms < 1000) as d,
                count(*) filter (where latency_ms >= 1000) as e,
                percentile_cont(0.95) within group (order by latency_ms) as p95
                SQL)->first();

        $subs = DB::table('subscriptions')->selectRaw('channel_id, count(*) as n')->groupBy('channel_id')->pluck('n', 'channel_id');
        $chan = DB::table('channels')->leftJoin('signals', fn ($j) => $j->on('signals.channel_id', '=', 'channels.id')->where('signals.created_at', '>=', $from))
            ->where('channels.active', true)->groupBy('channels.id', 'channels.title')
            ->selectRaw("channels.id, channels.title, count(signals.id) filter (where signals.status='parsed') as parsed, count(signals.id) filter (where signals.status='rejected') as rejected, max(signals.created_at) as last")
            ->orderByDesc('parsed')->limit(8)->get()
            ->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'parsed' => (int) $c->parsed, 'rejected' => (int) $c->rejected,
                'followers' => (int) ($subs[$c->id] ?? 0), 'last' => $c->last,
                'rate' => ($c->parsed + $c->rejected) ? (int) round(100 * $c->parsed / ($c->parsed + $c->rejected)) : null]);

        $plans = DB::table('users')->leftJoin('billing_subscriptions', 'billing_subscriptions.user_id', '=', 'users.id')
            ->selectRaw("coalesce(billing_subscriptions.plan_id, 'none') as plan, count(*) as n")->groupBy('plan')->pluck('n', 'plan');

        $titles = DB::table('channels')->pluck('title', 'id');
        $names = DB::table('users')->pluck('email', 'id');
        $feed = collect()
            ->merge(DB::table('signals')->orderByDesc('created_at')->limit(12)->get(['status', 'kind', 'symbol', 'side', 'channel_id', 'reason', 'created_at'])
                ->map(fn ($s) => ['type' => $s->status === 'parsed' ? 'signal' : 'rejected', 'at' => $s->created_at,
                    'text' => $s->status !== 'parsed' ? 'Post ignored: '.\App\Pipstream\IgnoredPost::explain($s->reason)['title'].' ('.str_replace('_', ' ', (string) $s->reason).')'
                        : match ($s->kind) {
                            'open' => 'Signal: '.strtoupper((string) $s->side).' '.$s->symbol,
                            'modify' => 'Follow-up: modify'.($s->symbol ? " {$s->symbol}" : ''),
                            'close' => 'Follow-up: close'.($s->symbol ? " {$s->symbol}" : ''),
                            default => 'Signal: '.trim("{$s->kind} {$s->symbol}"),
                        },
                    'sub' => $titles[$s->channel_id] ?? null]))
            ->merge(DB::table('orders')->orderByDesc('created_at')->limit(12)->get(['status', 'action', 'user_id', 'latency_ms', 'error', 'created_at'])
                ->map(fn ($o) => ['type' => $o->status === 'executed' ? 'order' : 'failed', 'at' => $o->created_at,
                    'text' => ucfirst($o->action).($o->status === 'executed' ? ' executed' : ' failed').($o->latency_ms ? " in {$o->latency_ms} ms" : ''),
                    'sub' => $names[$o->user_id] ?? null]))
            ->merge(DB::table('users')->orderByDesc('created_at')->limit(6)->get(['email', 'created_at'])
                ->map(fn ($u) => ['type' => 'signup', 'at' => $u->created_at, 'text' => 'New customer', 'sub' => $u->email]))
            ->sortByDesc('at')->take(14)->values();

        $p = config('pipstream.stream_prefix');
        $r = $bus->redis()->client();
        $workers = collect(['intake', 'risk', 'executor'])->map(function ($w) use ($r, $p) {
            $beat = $r->get("{$p}:health:{$w}");

            return ['name' => $w, 'healthy' => $beat && microtime(true) - (float) $beat < 30, 'last_beat' => $beat ? (float) $beat : null];
        });

        return [
            'days' => $days, 'bucket' => $bucket,
            'global_pause' => $kill->isOn(null),
            'workers' => $workers,
            'series' => $series,
            'now' => $now, 'before' => $before,
            'totals' => [
                'users' => DB::table('users')->count(),
                'telegram' => DB::table('telegram_accounts')->where('status', 'active')->whereNotNull('session_ciphertext')->count(),
                'channels' => DB::table('channels')->where('active', true)->count(),
                'open_positions' => DB::table('positions')->where('status', 'open')->count(),
            ],
            'latency' => ['buckets' => [['<100 ms', (int) $lat->a], ['100–250', (int) $lat->b], ['250–500', (int) $lat->c], ['0.5–1 s', (int) $lat->d], ['>1 s', (int) $lat->e]],
                'p95' => $lat->p95 !== null ? (int) round($lat->p95) : null],
            'channels' => $chan,
            'plans' => $plans,
            'feed' => $feed,
        ];
    }

    /**
     * The System page: is every part running and configured? Reports set/missing and counts
     * only, never a secret's value. Engine-only settings (Telegram API ID/hash, signing keys)
     * are reported by the engine workers themselves, since Laravel never holds them.
     */
    public function system(Request $req, Bus $bus)
    {
        $checks = [];
        $add = function (string $group, string $name, string $state, string $detail = '') use (&$checks) {
            $checks[] = compact('group', 'name', 'state', 'detail'); // state: ok | warn | fail
        };

        // ---------------------------------------------------------------- infrastructure
        try {
            DB::select('select 1');
            $add('Infrastructure', 'Database', 'ok', DB::connection()->getDatabaseName());
        } catch (Throwable $e) {
            $add('Infrastructure', 'Database', 'fail', 'not reachable');
        }
        $r = null;
        try {
            $r = $bus->redis()->client();
            $r->get(config('pipstream.stream_prefix').':health:intake');
            $add('Infrastructure', 'Redis', 'ok');
        } catch (Throwable $e) {
            $add('Infrastructure', 'Redis', 'fail', 'not reachable');
        }
        $beat = Cache::get('pipstream:consumer:beat');
        $add('Infrastructure', 'Event consumer (pipstream:consume)', $beat && microtime(true) - $beat < 30 ? 'ok' : 'fail',
            $beat ? 'last seen '.round(microtime(true) - $beat).'s ago' : 'not running: Telegram linking and alerts need it');
        try {
            $q = Queue::size();
            $add('Infrastructure', 'Queue', $q > 100 ? 'warn' : 'ok', "{$q} waiting (".config('queue.default').')');
        } catch (Throwable $e) {
            $add('Infrastructure', 'Queue', 'warn', 'size unknown');
        }
        $engine = EngineHealth::check();
        $add('Infrastructure', 'Engine service (health check)', $engine['reachable'] ? ($engine['ok'] ? 'ok' : 'fail') : 'fail',
            $engine['reachable'] ? ($engine['ok'] ? 'all workers up · '.config('pipstream.engine_url')
                : 'answering, but a worker is down: '.implode(', ', array_keys(array_filter($engine['workers'], fn ($w) => ! ($w['ok'] ?? false)))))
                : $engine['error'].': is the engine container running? Check its logs in NanoDeploi.');
        if ($engine['same_code'] !== null) {
            $add('Infrastructure', 'Engine code matches the website', $engine['same_code'] ? 'ok' : 'warn', $engine['same_code']
                ? "both {$engine['code']}" : "engine runs {$engine['code']}, website ships {$engine['site_code']}: redeploy the engine service");
        }

        // ---------------------------------------------------------------- engine workers
        $p = config('pipstream.stream_prefix');
        $workers = [];
        foreach (['intake', 'risk', 'executor'] as $w) {
            $beatW = $r?->get("{$p}:health:{$w}");
            $status = json_decode((string) ($r?->get("{$p}:health:{$w}:status") ?? ''), true) ?: null;
            $healthy = $beatW && microtime(true) - (float) $beatW < 30;
            $workers[] = ['name' => $w, 'healthy' => (bool) $healthy, 'last_beat' => $beatW ? (float) $beatW : null, 'status' => $status];
            $add('Engine', ucfirst($w).' worker', $healthy ? 'ok' : 'fail', $healthy ? 'heartbeat '.round(microtime(true) - (float) $beatW).'s ago' : 'no heartbeat');
        }
        $in = $workers[0]['status'];
        $risk = $workers[1]['status'];
        $ex = $workers[2]['status'];
        if ($risk) {
            $add('Engine', 'Intent signing key (risk)', $risk['signing_key'] ? 'ok' : 'fail', $risk['signing_key'] ? 'set' : 'PS_INTENT_SIGNING_KEY missing');
        }
        if ($ex) {
            $add('Engine', 'Intent verify key (executor)', $ex['verify_key'] ? 'ok' : 'fail', $ex['verify_key'] ? 'set' : 'PS_INTENT_VERIFY_KEY missing');
            $add('Engine', 'Broker credential key (executor)', $ex['executor_key'] ? 'ok' : 'fail', $ex['executor_key'] ? 'set' : 'PS_EXECUTOR_PRIVATE_KEY missing');
            $add('Engine', 'Brokers', 'ok', implode(', ', array_filter(['paper', $ex['mt5_configured'] ? 'MT5' : null, $ex['deriv_configured'] ? 'Deriv' : null])));
        }

        // ---------------------------------------------------------------- Telegram
        if ($in) {
            $mode = $in['telegram_mode'];
            $add('Telegram', 'API ID / hash (my.telegram.org)', $in['telegram_api_configured'] ? 'ok' : ($mode === 'real' ? 'fail' : 'warn'),
                $in['telegram_api_configured'] ? 'set' : 'PS_TELEGRAM_API_ID / PS_TELEGRAM_API_HASH missing in the engine env');
            $add('Telegram', 'Mode', $mode === 'real' ? 'ok' : 'warn', $mode === 'stand-in' ? 'stand-in Telegram (code 12345): not reading real channels' : $mode);
            $add('Telegram', 'Session key (intake)', $in['intake_key'] ? 'ok' : 'fail', $in['intake_key'] ? 'set' : 'PS_INTAKE_PRIVATE_KEY missing');
            $add('Telegram', 'Connected reader sessions', $in['sessions_connected'] > 0 ? 'ok' : 'warn', (string) $in['sessions_connected']);
            $add('Telegram', 'Channels being read', $in['channels_tracked'] && $in['channels_with_reader'] < $in['channels_tracked'] ? 'warn' : 'ok',
                "{$in['channels_with_reader']} of {$in['channels_tracked']} have a connected reader");
            $add('Telegram', '"PipStream read a signal" notes', $in['confirm_to_saved'] ? 'warn' : 'ok',
                $in['confirm_to_saved'] ? 'on: every post read is noted in the reader\'s Saved Messages (testing only)' : 'off');
        } else {
            $add('Telegram', 'Intake worker', 'fail', 'not reporting: is the engine running?');
        }
        $bot = BotSettings::token();
        $add('Telegram', 'PipStream bot', $bot ? 'ok' : 'warn', $bot ? '@'.BotSettings::username().' (Admin → Telegram bot shows the webhook check)' : 'no bot token: add it in Admin → Telegram bot. No Telegram alerts until then');

        // ---------------------------------------------------------------- web app config
        $add('Web app', 'App key', config('app.key') ? 'ok' : 'fail', config('app.key') ? 'set' : 'APP_KEY missing');
        $add('Web app', 'Environment', config('app.env') === 'production' && config('app.debug') ? 'fail' : 'ok',
            config('app.env').(config('app.debug') ? ', debug on' : ''));
        $add('Web app', 'Telegram session public key', config('pipstream.intake_public_key') ? 'ok' : 'fail',
            config('pipstream.intake_public_key') ? 'set' : 'PS_INTAKE_PUBLIC_KEY missing');
        $add('Web app', 'Broker credential public key', config('pipstream.executor_public_key') ? 'ok' : 'fail',
            config('pipstream.executor_public_key') ? 'set' : 'PS_EXECUTOR_PUBLIC_KEY missing');
        $bill = app(BillingService::class);
        $add('Web app', 'Payments', ! $bill->enabled() || $bill->checkoutAvailable() ? 'ok' : 'warn',
            ! $bill->enabled() ? 'off (BILLING_ENABLED=false): trial mode, nothing is charged'
                : ($bill->checkoutAvailable() ? 'on via '.config('billing.provider') : 'BILLING_ENABLED=true but '.config('billing.provider').' has no keys'));
        $mail = MailSettings::present();
        $add('Web app', 'Email (Resend)', $mail['source'] === 'none' ? 'warn' : 'ok', $mail['source'] === 'none'
            ? 'no Resend API key: set it in Admin → Email (password resets and welcome emails are not sent)'
            : "key {$mail['key_hint']} from ".($mail['source'] === 'admin' ? 'Admin → Email' : '.env').", sending as {$mail['from_address']}");
        if ($mail['test_to']) {
            $add('Web app', 'Email recipients', 'warn', "every email goes to {$mail['test_to']} (testing): customers don't get their own password reset or welcome emails. Clear \"send all mail to\" in Admin → Email.");
        }
        $add('Web app', 'Links in emails', str_starts_with(PublicUrl::base(), 'https://') || config('app.env') !== 'production' ? 'ok' : 'fail', PublicUrl::base());
        $slots = (int) config('pipstream.founding_slots');
        $taken = User::whereNotNull('founding_number')->count();
        $add('Web app', 'Founding members', 'ok', "{$taken} of {$slots} free-for-life spots taken");
        $sa = User::where('email', strtolower(trim((string) config('pipstream.superadmin_email'))))->first();
        $add('Web app', 'Superadmin', $sa?->isSuperadmin() ? 'ok' : 'warn', $sa?->isSuperadmin() ? $sa->email
            : (config('pipstream.superadmin_password') ? 'not seeded yet: run php artisan pipstream:superadmin --seed'
                : 'PS_SUPERADMIN_PASSWORD not set in .env'));

        // ---------------------------------------------------------------- monitoring (App\Pipstream\Watchdog)
        $last = Cache::get('watchdog:last_run');
        $to = $req->user()->isSuperadmin() ? implode(', ', Watchdog::operators()) : 'the operators';
        $add('Monitoring', 'Watchdog (scheduler)', $last && microtime(true) - $last < 180 ? 'ok' : 'fail', $last
            ? 'checked '.round(microtime(true) - $last).'s ago; alerts email '.$to
            : 'never ran: is the "scheduler" service (php artisan schedule:work) running?');
        $qb = Cache::get('pipstream:queue:beat');
        $add('Monitoring', 'Queue worker heartbeat', $qb && microtime(true) - $qb < Watchdog::QUEUE_GRACE_S ? 'ok' : 'fail',
            $qb ? 'last heartbeat job ran '.round(microtime(true) - $qb).'s ago' : 'no heartbeat job has run yet');
        $openAlerts = DB::table('system_alerts')->whereNull('resolved_at')->count();
        $add('Monitoring', 'Open incidents', $openAlerts ? 'fail' : 'ok', $openAlerts ? "{$openAlerts} open, listed at the top" : 'none');

        $acc = $req->user()->telegramAccounts()->orderByDesc('created_at')->first();

        return [
            'checks' => $checks,
            'alerts' => DB::table('system_alerts')->orderByRaw('resolved_at is not null')->orderByDesc('started_at')->limit(30)
                ->get(['id', 'key', 'severity', 'title', 'detail', 'started_at', 'resolved_at']),
            'workers' => $workers,
            'engine' => $engine,
            'my_telegram' => $acc ? ['linked' => $acc->isLinked(), 'status' => $acc->status, 'phone_hint' => $acc->phone_hint,
                'last_error' => $acc->last_error] : null,
        ];
    }

    /** Send a test note to the admin's own Telegram Saved Messages through the engine. */
    public function telegramTest(Request $req, TelegramLink $link)
    {
        $acc = $req->user()->telegramAccounts()->orderByDesc('created_at')->first();
        abort_unless($acc && $acc->isLinked(), 409, 'Connect your own Telegram first (Customer app → Telegram).');
        AuditLog::record($req->user()->id, 'telegram_test', 'telegram_account', $acc->id, []);

        return $link->request($acc, 'test');
    }

    public function killSwitch(Request $req, KillSwitch $kill)
    {
        $on = $req->validate(['on' => ['required', 'boolean']])['on'];
        $kill->set($on, null, $req->user()->id);

        return ['global_pause' => $on];
    }

    public function channels()
    {
        $readers = DB::table('channel_readers')->join('telegram_accounts', 'telegram_accounts.id', '=', 'channel_readers.telegram_account_id')
            ->get(['channel_readers.channel_id', 'channel_readers.role', 'telegram_accounts.id', 'telegram_accounts.status', 'telegram_accounts.phone_hint'])
            ->groupBy('channel_id');
        $subs = DB::table('subscriptions')->selectRaw('channel_id, count(*) as n')->groupBy('channel_id')->pluck('n', 'channel_id');
        $sig = DB::table('signals')->where('created_at', '>=', now()->subDays(7))
            ->selectRaw("channel_id, count(*) filter (where status='parsed') as parsed, count(*) filter (where status='rejected') as rejected")
            ->groupBy('channel_id')->get()->keyBy('channel_id');

        return [
            'channels' => Channel::orderBy('title')->get()->map(fn ($c) => [
                'id' => $c->id, 'title' => $c->title, 'username' => $c->username, 'tg_chat_id' => $c->tg_chat_id,
                'active' => $c->active, 'parser_profile_id' => $c->parser_profile_id, 'followers' => (int) ($subs[$c->id] ?? 0),
                'parsed_7d' => (int) ($sig[$c->id]->parsed ?? 0), 'rejected_7d' => (int) ($sig[$c->id]->rejected ?? 0),
                'readers' => ($readers[$c->id] ?? collect())->map(fn ($r) => ['account' => $r->id, 'role' => $r->role,
                    'status' => $r->status, 'phone_hint' => $r->phone_hint])->values()]),
            'profiles' => ParserProfile::orderBy('name')->get(['id', 'name', 'version', 'min_confidence', 'config']),
        ];
    }

    public function updateChannel(Request $req, Channel $channel, Bus $bus)
    {
        $d = $req->validate(['active' => ['sometimes', 'boolean'], 'title' => ['sometimes', 'string', 'max:200'],
            'parser_profile_id' => ['sometimes', 'exists:parser_profiles,id']]);
        $channel->update($d);
        AuditLog::record($req->user()->id, 'channel_updated', 'channel', $channel->id, $d);
        $bus->publish('config.changed', ['entity' => 'channel', 'entity_id' => $channel->id]);

        return ['ok' => true];
    }

    /**
     * A parser profile's channel wording: extra words for "close half", "SL to entry" and "close
     * all", the pip size per symbol when the channel counts differently, and whether management
     * posts that are not replies are trusted (Gold Hunter style "lock in half, shift to BE+").
     */
    public function updateProfile(Request $req, ParserProfile $profile, Bus $bus)
    {
        $d = $req->validate([
            'followups_without_reply' => ['sometimes', 'boolean'],
            'read_photos' => ['sometimes', 'boolean'],
            'photo_min_confidence' => ['sometimes', 'nullable', 'numeric', 'between:0.3,1'],
            'partial_words' => ['sometimes', 'array', 'max:40'], 'partial_words.*' => ['nullable', 'string', 'max:60'],
            'breakeven_words' => ['sometimes', 'array', 'max:40'], 'breakeven_words.*' => ['nullable', 'string', 'max:60'],
            'close_words' => ['sometimes', 'array', 'max:40'], 'close_words.*' => ['nullable', 'string', 'max:60'],
            'pip_sizes' => ['sometimes', 'array', 'max:40'], 'pip_sizes.*' => ['numeric', 'gt:0', 'max:1000'],
        ]);
        foreach (array_keys($d['pip_sizes'] ?? []) as $sym) {
            abort_unless(preg_match('/^[A-Z0-9._]{2,20}$/', (string) $sym), 422, "Symbol {$sym} looks wrong: use capitals like XAUUSD.");
        }
        foreach (['partial_words', 'breakeven_words', 'close_words'] as $k) {
            if (isset($d[$k])) {
                $d[$k] = array_values(array_unique(array_filter(array_map(fn ($w) => trim((string) $w), $d[$k]))));
            }
        }
        $config = array_merge((array) $profile->config, $d);
        if (array_key_exists('pip_sizes', $config)) {
            $config['pip_sizes'] = (object) ($config['pip_sizes'] ?? []); // {} not [] when empty: the engine expects a map
        }
        $profile->update(['config' => $config, 'version' => $profile->version + 1, 'updated_at' => now()]);
        AuditLog::record($req->user()->id, 'parser_profile_updated', 'parser_profile', $profile->id, $d);
        $bus->publish('config.changed', ['entity' => 'parser_profile', 'entity_id' => $profile->id]);

        return ['profile' => $profile->fresh()->only(['id', 'name', 'version', 'min_confidence', 'config'])];
    }

    /**
     * "Download test report": everything that happened to signals in the last few hours, in order,
     * so a test run can be checked afterwards: each post and how it parsed, what the engine decided
     * (intents and skips), what the broker did (orders), the trades with their SL/TP, and the
     * alerts customers got. No secrets: broker logins and keys are not in these tables.
     */
    public function testReport(Request $req)
    {
        $d = $req->validate(['hours' => ['nullable', 'integer', 'min:1', 'max:72'], 'channel_id' => ['nullable', 'string']]);
        $since = now()->subHours($d['hours'] ?? 6);
        $ch = $d['channel_id'] ?? null;
        $j = fn ($v) => is_string($v) ? (json_decode($v, true) ?? $v) : $v;

        $signals = DB::table('signals')->where('created_at', '>=', $since)->when($ch, fn ($q) => $q->where('channel_id', $ch))
            ->orderBy('created_at')->get()->map(fn ($s) => ['at' => $s->created_at, 'channel_id' => $s->channel_id,
                'message_id' => $s->message_id, 'reply_to_id' => $s->reply_to_id, 'edit_version' => $s->edit_version,
                'status' => $s->status, 'kind' => $s->kind, 'symbol' => $s->symbol, 'side' => $s->side,
                'confidence' => $s->confidence, 'reason' => $s->reason, 'signal_id' => $s->id,
                'text' => $j($s->payload)['raw_text'] ?? null, 'parsed' => $j($s->payload)]);
        $ids = $signals->pluck('signal_id');
        $intents = DB::table('trade_intents as i')->leftJoin('orders as o', 'o.intent_id', '=', 'i.id')
            ->where('i.created_at', '>=', $since)->when($ch, fn ($q) => $q->whereIn('i.signal_id', $ids))
            ->orderBy('i.created_at')->get(['i.created_at', 'i.signal_id', 'i.copy_rule_id', 'i.broker_account_id', 'i.action', 'i.payload',
                'o.status as order_status', 'o.ticket', 'o.price', 'o.volume as filled_volume', 'o.error', 'o.latency_ms'])
            ->map(function ($r) use ($j) {
                $p = $j($r->payload);

                return ['at' => $r->created_at, 'signal_id' => $r->signal_id, 'rule' => $r->copy_rule_id, 'broker_account_id' => $r->broker_account_id,
                    'action' => $r->action, 'symbol' => $p['symbol'] ?? null, 'side' => $p['side'] ?? null, 'volume' => $p['volume'] ?? null,
                    'sl' => $p['sl'] ?? null, 'tp' => $p['tp'] ?? null, 'tp_index' => $p['tp_index'] ?? null, 'ticket_target' => $p['ticket'] ?? null,
                    'close_volume' => $p['close_volume'] ?? null, 'order' => ['status' => $r->order_status, 'ticket' => $r->ticket,
                        'price' => $r->price, 'volume' => $r->filled_volume, 'error' => $r->error, 'latency_ms' => $r->latency_ms]];
            });
        $positions = DB::table('positions')->where(fn ($q) => $q->where('opened_at', '>=', $since)->orWhere('closed_at', '>=', $since))
            ->when($ch, fn ($q) => $q->where('channel_id', $ch))->orderBy('opened_at')
            ->get(['opened_at', 'closed_at', 'channel_id', 'source_message_id', 'signal_id', 'broker_account_id', 'tp_index', 'ticket',
                'symbol', 'side', 'volume', 'open_price', 'sl', 'tp', 'status', 'close_price', 'profit']);
        $users = DB::table('trade_intents')->where('created_at', '>=', $since)->distinct()->pluck('user_id');
        $alerts = DB::table('notifications')->where('created_at', '>=', $since)->whereIn('notifiable_id', $users)
            ->orderBy('created_at')->get(['created_at', 'notifiable_id', 'data'])
            ->map(fn ($n) => ['at' => $n->created_at, 'user_id' => $n->notifiable_id] + (array) $j($n->data));
        $rules = DB::table('copy_rules')->whereIn('id', $intents->pluck('rule')->unique())->get(['id', 'channel_id', 'mode', 'sizing_mode',
            'fixed_lots', 'risk_pct', 'max_lot', 'tp_split', 'limits']);
        $profiles = DB::table('channels as c')->leftJoin('parser_profiles as p', 'p.id', '=', 'c.parser_profile_id')
            ->when($ch, fn ($q) => $q->where('c.id', $ch))->get(['c.id as channel_id', 'c.title', 'p.id as profile', 'p.version', 'p.config']);

        return response()->json([
            'report' => 'PipStream test report', 'generated_at' => now()->toIso8601String(), 'since' => $since->toIso8601String(),
            'channel_id' => $ch, 'engine' => EngineHealth::check(),
            'counts' => ['posts' => $signals->count(), 'intents' => $intents->count(), 'positions' => $positions->count(), 'alerts' => $alerts->count()],
            'channels' => $profiles->map(fn ($p) => array_merge((array) $p, ['config' => $j($p->config)])),
            'copy_rules' => $rules->map(fn ($r) => array_merge((array) $r, ['limits' => $j($r->limits)])),
            'posts' => $signals, 'intents' => $intents, 'positions' => $positions, 'alerts' => $alerts,
        ], 200, ['Content-Disposition' => 'attachment; filename="pipstream-report-'.now()->format('Ymd-Hi').'.json"'], JSON_PRETTY_PRINT);
    }

    /** The "Test engine" button: each step from finding the engine to parsing a test signal. */
    public function engineTest(Bus $bus)
    {
        $r = null;
        try {
            $r = $bus->redis()->client();
        } catch (Throwable $e) {
        }

        return EngineHealth::test($r);
    }

    /** Ask the engine how a post would parse, without storing anything. */
    public function parsePreview(Request $req)
    {
        $d = $req->validate(['text' => ['required_without:image_b64', 'nullable', 'string', 'max:4000'], 'channel_id' => ['nullable', 'string'],
            'reply_to_id' => ['nullable', 'integer'],
            // a picture to read like a photo post (base64, at most ~5 MB): the text is its caption
            'image_b64' => ['nullable', 'string', 'max:7000000']]);
        $d['text'] ??= '';
        try {
            $res = Http::timeout(empty($d['image_b64']) ? 5 : 30)->post(rtrim(config('pipstream.engine_url'), '/').'/parse-preview', $d);
        } catch (Throwable $e) {
            abort(503, 'The engine is not reachable right now.');
        }
        if (in_array($res->status(), [422, 503], true) && ! empty($d['image_b64'])) {
            abort($res->status(), (string) ($res->json('detail') ?? 'That picture could not be read.'));
        }
        abort_unless($res->successful(), 503, 'The engine is not reachable right now.');

        return $res->json();
    }

    /**
     * Skipped-signals log: every post that wasn't copied, with counts by reason, channel and day,
     * plus the per-customer rule skips (limits, plan, pause). Raw codes stay next to the
     * customer wording (IgnoredPost) so the parser can be tuned.
     */
    public function skipped(Request $req)
    {
        $d = $req->validate(['days' => ['nullable', 'integer', 'in:1,7,30,90'], 'channel' => ['nullable', 'string', 'max:40'],
            'group' => ['nullable', 'in:missed,chatter'], 'reason' => ['nullable', 'string', 'max:60']]);
        $days = (int) ($d['days'] ?? 7);
        $from = now()->subDays($days);
        $chatter = IgnoredPost::chatterCodes();
        $base = DB::table('signals')->where('created_at', '>=', $from)->when($d['channel'] ?? null, fn ($q, $c) => $q->where('channel_id', $c));
        $rej = (clone $base)->where('status', 'rejected');

        // by reason: grouped on the main code (photo:/details folded in), with the customer title
        $byReason = (clone $rej)->selectRaw('reason, count(*) n')->groupBy('reason')->get()
            ->groupBy(fn ($r) => IgnoredPost::base($r->reason))
            ->map(function ($rows, $code) {
                $e = IgnoredPost::explain($code);

                return ['code' => $code, 'title' => $e['title'], 'not_a_trade' => $e['not_a_trade'], 'n' => (int) $rows->sum('n'),
                    'photo' => (int) $rows->filter(fn ($r) => IgnoredPost::explain($r->reason)['from_photo'])->sum('n')];
            })->sortByDesc('n')->values();

        $titles = DB::table('channels')->pluck('title', 'id');
        $byChannel = (clone $base)->selectRaw("channel_id, count(*) posts, count(*) filter (where status = 'parsed') parsed,
                count(*) filter (where status = 'rejected') rejected,
                count(*) filter (where status = 'rejected' and reason = any(?)) chatter", ['{'.implode(',', $chatter).'}'])
            ->groupBy('channel_id')->orderByDesc('rejected')->limit(20)->get()
            ->map(fn ($c) => ['id' => $c->channel_id, 'title' => $titles[$c->channel_id] ?? $c->channel_id, 'posts' => (int) $c->posts,
                'parsed' => (int) $c->parsed, 'missed' => (int) $c->rejected - (int) $c->chatter, 'chatter' => (int) $c->chatter,
                'rate' => $c->posts ? (int) round(100 * $c->parsed / $c->posts) : null]);

        $series = (clone $rej)->selectRaw("date_trunc('day', created_at)::date as day, count(*) n,
                count(*) filter (where reason = any(?)) chatter", ['{'.implode(',', $chatter).'}'])
            ->groupBy('day')->orderBy('day')->get()
            ->map(fn ($r) => ['day' => (string) $r->day, 'missed' => (int) $r->n - (int) $r->chatter, 'chatter' => (int) $r->chatter]);

        // per-customer skips after a post WAS read (limits, plan, paused, no price to size)
        $ruleSkips = DB::table('notifications')->where('created_at', '>=', $from)->whereRaw("data->>'kind' = 'signal_skipped'")
            ->when($d['channel'] ?? null, fn ($q, $c) => $q->whereRaw("data->>'channel_id' = ?", [$c]))
            ->selectRaw("coalesce(data->>'limit', 'other') as lim, count(*) n, count(distinct notifiable_id) users")
            ->groupBy('lim')->orderByDesc('n')->get()
            ->map(fn ($r) => ['code' => $r->lim, 'title' => ucfirst(ChannelTest::limit($r->lim)), 'n' => (int) $r->n, 'users' => (int) $r->users]);

        $list = (clone $rej)
            ->when(($d['group'] ?? null) === 'chatter', fn ($q) => $q->whereIn('reason', $chatter))
            ->when(($d['group'] ?? null) === 'missed', fn ($q) => $q->where(fn ($w) => $w->whereNull('reason')->orWhereNotIn('reason', $chatter)))
            ->when($d['reason'] ?? null, fn ($q, $code) => $q->where(fn ($w) => $w->where('reason', $code)->orWhere('reason', 'like', $code.':%')
                ->orWhere('reason', 'photo:'.$code)->orWhere('reason', 'like', 'photo:'.$code.':%')))
            ->orderByDesc('created_at')->limit(150)->get(['id', 'channel_id', 'message_id', 'reason', 'confidence', 'payload', 'created_at'])
            ->map(function ($s) use ($titles) {
                $p = json_decode($s->payload, true) ?: [];
                $e = IgnoredPost::explain($s->reason);

                return ['id' => $s->id, 'channel_id' => $s->channel_id, 'channel' => $titles[$s->channel_id] ?? null, 'message_id' => $s->message_id,
                    'reason' => $s->reason, 'title' => $e['title'], 'why' => $e['why'], 'not_a_trade' => $e['not_a_trade'],
                    'confidence' => $s->confidence, 'text' => $p['raw_text'] ?? '', 'at' => $s->created_at,
                    'photo' => (bool) ($p['from_photo'] ?? false), 'ocr_confidence' => $p['ocr_confidence'] ?? null];
            });

        $posts = (clone $base)->count();
        $rejected = (clone $rej)->count();
        $chat = (clone $rej)->whereIn('reason', $chatter)->count();

        return ['days' => $days,
            'totals' => ['posts' => $posts, 'parsed' => $posts - $rejected, 'not_copied' => $rejected, 'missed' => $rejected - $chat,
                'chatter' => $chat, 'rule_skips' => (int) $ruleSkips->sum('n')],
            'by_reason' => $byReason, 'by_channel' => $byChannel, 'series' => $series, 'rule_skips' => $ruleSkips,
            'channels' => DB::table('channels')->orderBy('title')->get(['id', 'title']),
            'rows' => $list];
    }

    public function review()
    {
        $titles = DB::table('channels')->pluck('title', 'id');

        return ['rejected' => DB::table('signals')->where('status', 'rejected')->orderByDesc('created_at')->limit(100)
            ->get(['id', 'channel_id', 'message_id', 'reason', 'confidence', 'payload', 'created_at'])
            ->map(fn ($s) => ['id' => $s->id, 'channel_id' => $s->channel_id, 'channel' => $titles[$s->channel_id] ?? null,
                'message_id' => $s->message_id, 'reason' => $s->reason, 'confidence' => $s->confidence,
                'text' => json_decode($s->payload, true)['raw_text'] ?? '', 'at' => $s->created_at,
                // read from a picture (OCR): how clearly it read, 0..1
                'photo' => (bool) (json_decode($s->payload, true)['from_photo'] ?? false),
                'ocr_confidence' => json_decode($s->payload, true)['ocr_confidence'] ?? null])];
    }

    public function users(Request $req)
    {
        $d = $req->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:active,suspended'],
            'role' => ['nullable', 'in:superadmin,admin,customer'], 'billing' => ['nullable', 'in:trialing,active,past_due,canceled,expired']]);
        $q = User::query()->with('billing.plan')->orderByDesc('created_at');
        if (! empty($d['billing'])) {
            $q->whereHas('billing', fn ($w) => $w->where('status', $d['billing']));
        }
        if ($s = trim($d['q'] ?? '')) {
            $q->where(fn ($w) => $w->where('email', 'ilike', "%{$s}%")->orWhere('name', 'ilike', "%{$s}%")->orWhere('id', $s));
        }
        foreach (['status', 'role'] as $f) {
            if (! empty($d[$f])) {
                $q->where($f, $d[$f]);
            }
        }
        $users = $q->limit(200)->get();
        $ids = $users->pluck('id');
        $badges = \App\Pipstream\Badges::forMany($users);
        $chan = DB::table('subscriptions')->whereIn('user_id', $ids)->selectRaw('user_id, count(*) n')->groupBy('user_id')->pluck('n', 'user_id');
        $tg = DB::table('telegram_accounts')->whereIn('user_id', $ids)->where('status', 'active')->whereNotNull('session_ciphertext')->pluck('user_id')->flip();
        $open = DB::table('positions')->whereIn('user_id', $ids)->where('status', 'open')->selectRaw('user_id, count(*) n')->groupBy('user_id')->pluck('n', 'user_id');
        $brokers = DB::table('broker_accounts')->whereIn('user_id', $ids)->where('connector', '<>', 'paper')->selectRaw('user_id, count(*) n')->groupBy('user_id')->pluck('n', 'user_id');

        return ['users' => $users->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'status' => $u->status,
            'paused' => (bool) $u->kill_switch, 'plan' => $u->billing?->plan_id, 'founding' => $u->founding_number, 'billing' => $u->billing?->status,
            'access' => Entitlements::state($u->billing), 'until' => $u->billing?->current_period_end, 'review' => $u->billing?->review_reason,
            'badges' => $badges[$u->id] ?? [],
            'channels' => (int) ($chan[$u->id] ?? 0), 'open_trades' => (int) ($open[$u->id] ?? 0),
            'telegram' => isset($tg[$u->id]), 'brokers' => (int) ($brokers[$u->id] ?? 0), 'joined' => $u->created_at, 'last_seen' => $u->last_seen_at])];
    }

    /** One customer: everything support needs on one screen. Never returns credentials or session secrets.
     *  Opening a customer's record is itself recorded in the audit log. */
    public function user(Request $req, User $user)
    {
        AuditLog::record($req->user()->id, 'admin_viewed_customer', 'user', $user->id);
        $b = $user->billing;
        $titles = DB::table('channels')->pluck('title', 'id');

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'founding' => $user->founding_number,
                'status' => $user->status, 'paused' => (bool) $user->kill_switch, 'joined' => $user->created_at, 'last_seen' => $user->last_seen_at,
                'algorithm' => \App\Pipstream\Algorithm::allowed($user)],
            'billing' => $b ? ['plan' => $b->plan_id, 'status' => $b->status, 'period_end' => $b->current_period_end, 'provider' => $b->provider,
                'cancel_at_period_end' => (bool) $b->cancel_at_period_end, 'grace_until' => $b->grace_until, 'review' => $b->review_reason] : null,
            // what this customer can use now, and the limits that apply (App\Pipstream\Billing\Entitlements)
            'access' => Entitlements::resolve($b),
            'badges' => \App\Pipstream\Badges::for($user),
            'telegram' => $user->telegramAccounts()->orderByDesc('created_at')->get()->map(fn ($a) => [
                'id' => $a->id, 'status' => $a->status, 'linked' => $a->isLinked(), 'phone_hint' => $a->phone_hint,
                'last_error' => $a->last_error, 'since' => $a->created_at]),
            'channels' => DB::table('subscriptions')->join('channels', 'channels.id', '=', 'subscriptions.channel_id')
                ->leftJoin('copy_rules', fn ($j) => $j->on('copy_rules.channel_id', '=', 'channels.id')->on('copy_rules.user_id', '=', 'subscriptions.user_id'))
                ->where('subscriptions.user_id', $user->id)
                ->get(['channels.id', 'channels.title', 'channels.username', 'channels.active', 'copy_rules.mode', 'copy_rules.enabled', 'copy_rules.sizing_mode', 'subscriptions.created_at']),
            'brokers' => $user->brokerAccounts()->get()->map(fn ($a) => ['id' => $a->id, 'connector' => $a->connector, 'label' => $a->label,
                'enabled' => (bool) $a->enabled, 'since' => $a->created_at]),
            'trades' => DB::table('positions')->where('user_id', $user->id)->orderByDesc('opened_at')->limit(15)
                ->get(['id', 'symbol', 'side', 'volume', 'open_price', 'close_price', 'status', 'profit', 'channel_id', 'opened_at', 'closed_at'])
                ->map(fn ($t) => (array) $t + ['channel' => $titles[$t->channel_id] ?? null]),
            'stats' => [
                'open' => DB::table('positions')->where('user_id', $user->id)->where('status', 'open')->count(),
                'orders_30d' => DB::table('orders')->where('user_id', $user->id)->where('created_at', '>=', now()->subDays(30))->where('status', 'executed')->count(),
                'failed_30d' => DB::table('orders')->where('user_id', $user->id)->where('created_at', '>=', now()->subDays(30))->where('status', 'failed')->count(),
                'profit_30d' => (float) DB::table('positions')->where('user_id', $user->id)->where('closed_at', '>=', now()->subDays(30))->sum('profit'),
            ],
            'audit' => AuditLog::where('subject_user_id', $user->id)->orderByDesc('seq')->limit(30)
                ->get(['uid', 'at', 'actor', 'actor_type', 'action', 'entity', 'entity_id', 'outcome', 'reason', 'detail']),
            'security' => ['two_factor' => $user->two_factor_email_at !== null, 'two_factor_since' => $user->two_factor_email_at,
                'sessions' => LoginSessions::active($user),
                'history' => LoginSessions::history($user, 20)],
        ];
    }

    public function userStatus(Request $req, User $user, Bus $bus)
    {
        $s = $req->validate(['status' => ['required', 'in:active,suspended']])['status'];
        abort_if($user->id === $req->user()->id, 422, 'You cannot suspend yourself.');
        $user->forceFill(['status' => $s])->save();
        if ($s === 'suspended') { // signed out everywhere on their next request; the engine skips their trades
            LoginSessions::revokeAll($user, 'suspended');
        }
        AuditLog::record($req->user()->id, "user_{$s}", 'user', $user->id, reason: $req->input('reason'));
        $bus->publish('config.changed', ['entity' => 'user', 'entity_id' => $user->id]);

        return ['status' => $s];
    }

    /** Pause or resume one customer's copying (their own kill switch). */
    public function userPause(Request $req, User $user, KillSwitch $kill)
    {
        $on = $req->validate(['on' => ['required', 'boolean']])['on'];
        $kill->set($on, $user->id, $req->user()->id);
        $user->forceFill(['kill_switch' => $on])->save();

        return ['paused' => $on];
    }

    /** Superadmin: who may run the trading algorithm. Off = plain copying from the next signal; open trades stay. */
    public function userAlgorithm(Request $req, User $user, Bus $bus)
    {
        $on = $req->validate(['on' => ['required', 'boolean']])['on'];
        abort_if($user->isSuperadmin(), 422, 'The superadmin always has the algorithm.');
        $changed = DB::transaction(function () use ($user, $on) {
            $user->forceFill(['algo_access' => $on])->save();

            return $on ? [] : \App\Pipstream\Algorithm::stop($user->id);
        });
        foreach ($changed as $id) {
            $bus->publish('config.changed', ['entity' => 'copy_rule', 'entity_id' => $id]);
        }
        AuditLog::record($req->user()->id, $on ? 'user_algorithm_on' : 'user_algorithm_off', 'user', $user->id, ['channels' => count($changed)]);

        return ['algorithm' => $on];
    }

    /** Ping the customer's MetaTrader terminals (EA) from support. */
    public function userPing(Request $req, User $user, EaPing $ping)
    {
        $eas = $user->brokerAccounts()->where('enabled', true)->where('connector', 'ea_bridge')->orderBy('created_at')->limit(5)->get();
        AuditLog::record($req->user()->id, 'admin_ea_ping', 'user', $user->id);

        return ['pings' => $ping->run($eas)];
    }

    public function userRole(Request $req, User $user)
    {
        $role = $req->validate(['role' => ['required', 'in:viewer,support,admin,customer']])['role'];
        abort_if($user->id === $req->user()->id, 422, 'You cannot change your own role.');
        abort_if($user->isSuperadmin(), 422, 'The superadmin\'s role cannot be changed here.');
        $user->forceFill(['role' => $role])->save();
        AuditLog::record($req->user()->id, 'user_role', 'user', $user->id, ['role' => $role]);

        return ['role' => $role];
    }

    /**
     * Trial access: grant (a new trial, or a fresh one after it ended), extend (more days), revoke (end it now).
     * Logged with the reason. Revoking only stops new copies: open trades, stop losses and take profits
     * are never touched, and the customer manages them in MetaTrader or their broker's app.
     */
    public function userTrial(Request $req, User $user, Bus $bus)
    {
        $d = $req->validate(['action' => ['sometimes', 'in:grant,extend,revoke'], 'days' => ['required_unless:action,revoke', 'nullable', 'integer', 'min:1', 'max:90'],
            'reason' => ['required_if:action,revoke', 'nullable', 'string', 'min:3', 'max:300']]);
        $action = $d['action'] ?? 'extend';
        $days = (int) ($d['days'] ?? 0);
        $b = $user->billing()->with('plan')->first();
        abort_if($b?->plan_id === 'lifetime', 422, 'This customer is free for life already.');
        $state = Entitlements::state($b);
        $trialPlan = (string) config('pipstream.default_plan', 'trial');

        if ($action === 'grant') {
            abort_if($b && in_array($state, ['active', 'canceling', 'grace'], true) && ($b->plan?->price_cents ?? 0) > 0, 422,
                'This customer has a paid plan. Extend it instead.');
            abort_if($state === 'trial', 422, 'This customer is already on a trial. Extend it instead.');
            $b = BillingSubscription::updateOrCreate(['user_id' => $user->id], ['plan_id' => $trialPlan, 'status' => 'trialing',
                'provider' => $b?->provider === 'seed' ? 'seed' : null, 'current_period_end' => now()->addDays($days), 'grace_until' => null,
                'cancel_at_period_end' => false, 'canceled_at' => null]);
        } elseif ($action === 'extend') {
            abort_unless($b, 422, 'This customer has no plan yet. Grant a trial instead.');
            $from = $b->current_period_end && $b->current_period_end->isFuture() ? $b->current_period_end : now();
            $b->forceFill(['current_period_end' => $from->copy()->addDays($days),
                'status' => in_array($b->status, ['canceled', 'past_due', 'expired'], true) ? 'trialing' : $b->status])->save();
        } else {
            abort_unless($b && $state === 'trial', 422, 'Only an active trial can be revoked here.');
            $b->forceFill(['status' => 'canceled', 'current_period_end' => now()])->save();
        }
        AuditLog::record($req->user()->id, ['grant' => 'trial_granted', 'extend' => 'trial_extended', 'revoke' => 'trial_revoked'][$action],
            'user', $user->id, array_filter(['days' => $days ?: null, 'until' => $b->current_period_end?->toIso8601String()]), reason: $d['reason'] ?? null);
        Accounts::safely(fn () => $bus->publish('billing.changed', ['user_id' => $user->id, 'plan_id' => $b->plan_id, 'status' => $b->status]));

        return ['period_end' => $b->current_period_end, 'status' => $b->status, 'state' => Entitlements::state($b->fresh())];
    }

    /** Support: sign a customer out of every device (e.g. they lost a phone). A reason is required. */
    public function userSignOut(Request $req, User $user)
    {
        $reason = $req->validate(['reason' => ['required', 'string', 'min:3', 'max:300']])['reason'];
        $n = LoginSessions::revokeAll($user, 'revoked_by_support');
        AuditLog::record($req->user()->id, 'admin_sessions_revoked', 'user', $user->id, ['count' => $n], reason: $reason);

        return ['revoked' => $n];
    }

    /** Superadmin: turn off a customer's two-step sign-in after verifying who they are (lost inbox access). */
    public function userResetTwoFactor(Request $req, User $user)
    {
        $reason = $req->validate(['reason' => ['required', 'string', 'min:3', 'max:300']])['reason'];
        abort_unless($user->two_factor_email_at, 422, 'Two-step sign-in is already off for this customer.');
        $user->forceFill(['two_factor_email_at' => null])->save();
        LoginSessions::revokeAll($user, 'revoked_by_support');
        AuditLog::record($req->user()->id, 'admin_two_factor_reset', 'user', $user->id, reason: $reason);
        Accounts::mailNow($user, new SecurityNotice('two_factor_reset'));

        return ['ok' => true];
    }
}
