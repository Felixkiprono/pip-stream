<?php

namespace App\Pipstream\Bot;

use App\Http\Controllers\BrokerController;
use App\Models\BrokerAccount;
use App\Models\Channel;
use App\Models\CopyRule;
use App\Models\User;
use App\Pipstream\Accounts;
use App\Pipstream\KillSwitch;
use App\Pipstream\Presets;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the bot shows. Each screen returns [text, buttons]; buttons are rows of
 * label => callback data (or an https link). Words are plain and short on purpose: most
 * customers are not technical, so every screen says what is going on and what to tap next,
 * and anything bigger (brokers, real money, charts) links to the app.
 */
class BotScreens
{
    public const MENU = [
        'status' => '📊 Status', 'trades' => '📈 My trades', 'pnl' => '💰 Profit', 'channels' => '📡 Channels',
        'pause' => '⏸ Pause copying', 'resume' => '▶️ Resume copying', 'plan' => '💳 My plan', 'settings' => '⚙️ Settings',
        'help' => '💬 Help', 'app' => '🌐 Open app', 'activity' => '🧾 Activity', 'security' => '🔐 Security', 'feedback' => '✍️ Feedback',
    ];

    /** The same account words as the app: Practice, Demo, LIVE · real money. */
    public const KIND = ['practice' => '🧪 Practice', 'demo' => '🎓 Demo', 'live' => '🔴 LIVE · real money', 'unknown' => '❔ Not checked in yet'];

    /** Activity log outcomes, in the app's words. */
    public const OUTCOME = [
        'executed' => '✅ Filled', 'partial' => '🟠 Partly filled', 'failed' => '❌ Refused', 'no_response' => '⚠️ No answer from MetaTrader',
        'submitted' => '⏳ Sent, waiting for an answer', 'skipped' => '⛔ Skipped by a rule or limit', 'no_action' => '➖ No rule acted on it',
        'ignored' => '💬 Not read as a signal',
    ];

    public const RISK = '⚠️ Trading is risky: you can lose money, including on copied signals. Past results don\'t predict future ones. PipStream is software, not financial advice.';

    public function __construct(private KillSwitch $kill, private Accounts $accounts) {}

    /** The big buttons at the bottom of the chat (Telegram's reply keyboard). */
    public function keyboard(User $u): array
    {
        $m = self::MENU;

        return BotApi::markup([
            [$m['status'], $m['activity']],
            [$m['trades'], $m['pnl']],
            [$m['channels'], $this->paused($u) ? $m['resume'] : $m['pause']],
            [$m['plan'], $m['settings'], $m['help']],
        ], true);
    }

    public function paused(User $u): bool
    {
        return (bool) rescue(fn () => $this->kill->isOn($u->id), (bool) $u->kill_switch, false);
    }

    // ---------------------------------------------------------------- not linked yet
    public function welcome(?string $name = null): array
    {
        return ['👋 Hi'.($name ? " {$name}" : '')."! I'm the PipStream bot.\n\n"
            ."I send you a message when PipStream copies a trade for you, and you can check and control your copying right here.\n\n"
            ."First, connect your PipStream account. It takes a minute.\n\n".self::RISK,
            [['🔗 Connect my account' => 'link'], ['🆕 Create a free account' => Bot::app('/signup')], ['❓ What is PipStream?' => 'about']]];
    }

    public function about(): array
    {
        return ["PipStream copies the trading signals from Telegram channels you follow into your trading account, automatically.\n\n"
            ."1. You connect your Telegram (so PipStream can read your channels).\n"
            ."2. You pick the channels to copy.\n"
            ."3. Every new signal is copied for you, first into a free Practice account (no real money).\n\n"
            ."When you're ready, a MetaTrader demo or real account can be added. Trades are then placed by MetaTrader with the PipStream EA, running on your own computer or VPS.\n\n"
            ."Setting it up is easiest in the app. After that, this bot keeps you posted.\n\n".self::RISK,
            [['🆕 Create a free account' => Bot::app('/signup')], ['🔗 I already have an account' => 'link'], ['📄 How it works' => Bot::app('/how-it-works'), '⚠️ Risk disclosure' => Bot::app('/risk')]]];
    }

    // ---------------------------------------------------------------- linked
    public function menu(User $u): array
    {
        $first = trim(explode(' ', (string) $u->name)[0] ?? '');

        return ['Hi'.($first !== '' ? " {$first}" : '')."! Tap a button below.\n\n"
            ."📊 Status: is PipStream working (system health)\n"
            ."🧾 Activity: what happened to each signal\n"
            ."📈 My trades: what is open right now\n"
            ."💰 Profit: your trading results\n"
            ."📡 Channels: pause, change or follow channels\n"
            ."⏸ Pause: stop new trades any time\n\n"
            .'Anything else? Just type your question and our team will answer here.', []];
    }

    /**
     * System health only: is copying on, are channels posting and being read, are orders sent and
     * answered, which accounts are connected. Money is on the Profit screen, as in the app: a
     * healthy copier can still follow a losing strategy.
     */
    public function status(User $u): array
    {
        $paused = $this->paused($u);
        $global = (bool) rescue(fn () => $this->kill->isOn(null), false, false);
        $h = $this->health($u);
        $lines = ['📊 Status · system health, last 24 h', ''];
        $lines[] = 'Copying: '.($global ? '⛔ Stopped for everyone right now (we are on it)' : ($paused ? '⏸ Paused by you' : '✅ On'));
        if ($h['incident'] ?? false) {
            $lines[] = '⚠️ PipStream is looking into a service problem right now. Copying may be delayed.';
        }
        $tg = $u->telegramAccounts()->orderByDesc('created_at')->first();
        $linked = $tg && $tg->isLinked();
        $channels = DB::table('subscriptions')->where('user_id', $u->id)->count();
        $lines[] = 'Your Telegram: '.($linked ? '✅ Connected' : '⚠️ Not connected (PipStream can\'t read your channels)')
            .' · '.($channels ? $channels.' channel'.($channels === 1 ? '' : 's').' followed' : 'no channels yet');
        if ($h) {
            $p = $h['pipeline'];
            $problems = $p['failed'] + $p['no_answer'];
            $lines[] = '';
            $lines[] = "Posts received: {$p['received']} · read as signals: {$p['parsed']} · skipped by your rules: {$p['skipped']}";
            $lines[] = "Orders sent: {$p['requests']} · filled: {$p['filled']} · ".($problems ? "❌ refused or no answer: {$problems}" : 'refused or no answer: 0');
            if ($p['median_ms'] !== null) {
                $lines[] = 'Post → fill: '.self::ms($p['median_ms']).' (median)';
            }
            $lines[] = '';
            foreach ($h['accounts'] as $a) {
                $lines[] = self::KIND[$a['kind']].' · '.($a['label'] ?: $a['platform']).' '.($a['connected'] ? '✅' : ($a['kind'] === 'unknown' ? '⏳ waiting to connect' : '🔌 offline'))
                    .($a['failed_24h'] + $a['no_answer_24h'] ? ' · '.($a['failed_24h'] + $a['no_answer_24h']).' problem'.($a['failed_24h'] + $a['no_answer_24h'] === 1 ? '' : 's') : '');
            }
        } else {
            foreach ($u->brokerAccounts()->where('enabled', true)->orderBy('created_at')->get() as $b) {
                $lines[] = $this->brokerLine($b);
            }
        }
        $lines[] = '';
        $lines[] = 'Plan: '.$this->planLine($u);
        $lines[] = '';
        $lines[] = 'This shows whether PipStream is working, not whether you made money. Tap 💰 Profit for your trading results.';

        $todo = [];
        if (! $linked) {
            $todo['🔗 Connect Telegram in the app'] = Bot::app('/start/telegram');
        } elseif (! $channels) {
            $todo['➕ Follow a channel'] = 'm:follow';
        }
        $bad = $h && ($h['pipeline']['failed'] + $h['pipeline']['no_answer']) > 0;

        return [implode("\n", $lines), array_values(array_filter([
            $todo ?: null,
            [$paused ? '▶️ Resume copying' : '⏸ Pause copying' => $paused ? 'p:0' : 'p:1'],
            [($bad ? '🔎 See what failed' : '🧾 Activity log') => 'm:activity', '💰 Profit' => 'm:pnl'],
            $u->brokerAccounts()->where('enabled', true)->where('connector', 'ea_bridge')->exists() ? ['📶 Ping MetaTrader' => 'm:ping'] : null,
            ['🌐 Open PipStream' => Bot::app()],
        ]))];
    }

    /** The app's own health numbers (Home → System health), for this customer only. Null if they can't be read. */
    public function health(User $u): ?array
    {
        return rescue(function () use ($u) {
            $r = \Illuminate\Http\Request::create('/api/v1/health');
            $r->setUserResolver(fn () => $u);

            return app()->call([app(\App\Http\Controllers\HomeController::class), 'health'], ['r' => $r]);
        }, null, false);
    }

    /** Practice / demo / live / unknown for one account, the way the app decides it. */
    public function kindOf(BrokerAccount $b): string
    {
        if ($b->connector === 'paper') {
            return 'practice';
        }
        $k = rescue(fn () => app(BrokerController::class)->present($b)['money']['kind'] ?? null, null, false);

        return $k === 'real' ? 'live' : ($k === 'demo' ? 'demo' : 'unknown');
    }

    /** @return array<string, string> broker account id => kind */
    public function kinds(User $u): array
    {
        return $u->brokerAccounts()->get()->mapWithKeys(fn ($b) => [$b->id => $this->kindOf($b)])->all();
    }

    public static function ms(?int $v): string
    {
        return $v === null ? '—' : ($v < 1000 ? "{$v} ms" : number_format($v / 1000, 1).' s');
    }

    /** /ping or "📶 Ping MetaTrader": ask each MetaTrader terminal to answer right now. */
    public function ping(User $u): array
    {
        $eas = $u->brokerAccounts()->where('enabled', true)->where('connector', 'ea_bridge')->orderBy('created_at')->limit(3)->get();
        if ($eas->isEmpty()) {
            return ["You don't have a MetaTrader account connected yet. Add one in the app under Brokers.", [['🌐 Open PipStream' => Bot::app('/app/brokers')]]];
        }
        $lines = array_column(app(\App\Pipstream\EaPing::class)->run($eas), 'text');
        $down = array_filter($lines, fn ($l) => str_contains($l, '🔌'));

        return ["📶 Ping MetaTrader\n\n".implode("\n\n", $lines), array_values(array_filter([
            ['🔁 Ping again' => 'm:ping'],
            $down ? ['🔧 Fix it in the app' => Bot::app('/app/brokers')] : null,
            ['📊 Status' => 'm:status'],
        ]))];
    }

    private function brokerLine(BrokerAccount $b): string
    {
        $label = $b->label ?: ucfirst($b->connector);
        $kind = self::KIND[$this->kindOf($b)];
        if ($b->connector === 'paper') {
            return "{$kind} · {$label} ✅";
        }
        try {
            $p = app(BrokerController::class)->present($b);
        } catch (Throwable) {
            return "{$kind} · {$label} ❔";
        }
        if ($p['connected']) {
            return "{$kind} · {$label} ✅ online";
        }

        return "{$kind} · {$label} ".((($p['status']['state'] ?? null) === 'connecting') ? '⏳ waiting to connect' : '🔌 offline');
    }

    /** One line, the app's words. Founding and lifetime members are never asked to pay. */
    public function planLine(User $u): string
    {
        $p = $this->accounts->plan($u);
        if ($p['founding_member']) {
            return '🏅 Founding Member'.($p['founding'] ? " #{$p['founding']}" : '').' · nothing to pay';
        }
        if ($p['lifetime']) {
            return '🏅 Lifetime member · free for life';
        }
        $left = $p['days_left'];
        $name = $p['tier'] === 'premium' ? $p['name'] : ($p['status'] === 'trialing' ? 'Free trial' : 'Free plan');
        $extra = collect($p['badges'] ?? [])->whereIn('key', ['early_access', 'hosting'])
            ->map(fn ($b) => \App\Pipstream\Badges::EMOJI[$b['key']].' '.$b['label'])->implode(' · ');

        return ($extra ? "$extra · " : '').$name.($left !== null ? ($left > 0 ? " · {$left} day".($left === 1 ? '' : 's').' left' : ' · ended') : '');
    }

    public function trades(User $u): array
    {
        $open = DB::table('positions')->where('user_id', $u->id)->where('status', 'open')->orderByDesc('opened_at')->limit(10)->get();
        $count = DB::table('positions')->where('user_id', $u->id)->where('status', 'open')->count();
        if (! $count) {
            return ["📈 No open trades right now.\n\nWhen a channel you follow posts a signal, PipStream copies it and tells you here.",
                [['📜 Recent closed trades' => 'm:closed'], ['📡 My channels' => 'm:channels']]];
        }
        $titles = DB::table('channels')->whereIn('id', $open->pluck('channel_id'))->pluck('title', 'id');
        $acct = DB::table('broker_accounts')->where('user_id', $u->id)->get(['id', 'label', 'connector'])->keyBy('id');
        $kinds = $this->kinds($u);
        $lines = ["📈 Open trades ({$count})", ''];
        foreach ($open as $i => $p) {
            $a = $acct[$p->broker_account_id] ?? null;
            $lines[] = ($i + 1).'. '.strtoupper((string) $p->side).' '.self::n($p->volume).' '.$p->symbol.' @ '.self::n($p->open_price)
                .($p->sl ? ' · SL '.self::n($p->sl) : '').($p->tp ? ' · TP '.self::n($p->tp) : '')
                .($p->profit !== null ? ' · '.self::money((float) $p->profit) : '');
            $kind = $kinds[$p->broker_account_id] ?? 'unknown';
            $lines[] = '    '.($titles[$p->channel_id] ?? 'channel').' · '.self::KIND[$kind].($kind !== 'practice' && $a?->label ? ' · '.$a->label : '');
        }
        if ($count > 10) {
            $lines[] = '…and '.($count - 10).' more in the app.';
        }

        return [implode("\n", $lines), [
            ['🛑 Close all trades' => 'ca:ask'],
            ['🔄 Refresh' => 'm:trades', '📜 Recent closed' => 'm:closed'],
            ['🌐 See all in the app' => Bot::app('/app/trades')],
        ]];
    }

    public function closed(User $u): array
    {
        $rows = DB::table('positions')->where('user_id', $u->id)->where('status', 'closed')->orderByDesc('closed_at')->limit(8)->get();
        if ($rows->isEmpty()) {
            return ['📜 No closed trades yet.', [['📈 Open trades' => 'm:trades']]];
        }
        $lines = ['📜 Last closed trades', ''];
        foreach ($rows as $p) {
            $lines[] = ((float) $p->profit >= 0 ? '🟢 ' : '🔴 ').strtoupper((string) $p->side).' '.$p->symbol.' · '.self::money((float) $p->profit)
                .' · '.\Illuminate\Support\Carbon::parse($p->closed_at)->diffForHumans();
        }

        return [implode("\n", $lines), [['📈 Open trades' => 'm:trades', '💰 Profit' => 'm:pnl']]];
    }

    /** Trading results, kept apart by account kind: practice money never adds up with real money. */
    public function pnl(User $u): array
    {
        $kinds = $this->kinds($u);
        $groups = [];
        foreach ($kinds as $id => $k) {
            $groups[$k === 'unknown' ? 'demo_or_live' : $k][] = $id;
        }
        $row = fn (array $ids, $from) => DB::table('positions')->where('user_id', $u->id)->whereIn('broker_account_id', $ids)->where('status', 'closed')->where('closed_at', '>=', $from)
            ->selectRaw('count(*) as n, coalesce(sum(profit), 0) as pnl, count(*) filter (where profit > 0) as wins, count(*) filter (where profit < 0) as losses')->first();
        $rate = fn ($r) => ($r->wins + $r->losses) ? ' · '.round(100 * $r->wins / ($r->wins + $r->losses)).'% wins' : '';
        $lines = ['💰 Your trading results (closed trades)'];
        $order = ['live' => self::KIND['live'], 'demo' => self::KIND['demo'], 'demo_or_live' => '❔ Broker account (demo or real not confirmed yet)', 'practice' => self::KIND['practice'].' (simulated, no real money)'];
        $any = false;
        foreach ($order as $k => $title) {
            if (empty($groups[$k])) {
                continue;
            }
            $t = $row($groups[$k], now()->startOfDay());
            $w = $row($groups[$k], now()->subDays(7));
            $m = $row($groups[$k], now()->subDays(30));
            $open = (float) DB::table('positions')->where('user_id', $u->id)->whereIn('broker_account_id', $groups[$k])->where('status', 'open')->sum('profit');
            $openN = DB::table('positions')->where('user_id', $u->id)->whereIn('broker_account_id', $groups[$k])->where('status', 'open')->count();
            if (! $m->n && ! $openN && $k !== 'practice') {
                continue;
            }
            $any = true;
            array_push($lines, '', $title,
                'Today: '.self::money((float) $t->pnl)." ({$t->n} trade".($t->n == 1 ? '' : 's').')',
                'Last 7 days: '.self::money((float) $w->pnl)." ({$w->n})".$rate($w),
                'Last 30 days: '.self::money((float) $m->pnl)." ({$m->n})".$rate($m));
            if ($openN) {
                $lines[] = "Open now: {$openN} trade".($openN === 1 ? '' : 's').' · '.self::money($open);
            }
        }
        if (! $any) {
            $lines[] = '';
            $lines[] = 'No closed trades yet.';
        }
        array_push($lines, '', 'Amounts are in each account\'s currency. Practice results are simulated and are never added to real money.', '', self::RISK);

        return [implode("\n", $lines),
            [['📈 My trades' => 'm:trades', '📜 Recent closed' => 'm:closed'], ['📊 Charts in the app' => Bot::app('/app/insights')]]];
    }

    public function channels(User $u): array
    {
        $rules = CopyRule::where('user_id', $u->id)->get()->keyBy('channel_id');
        $list = Channel::join('subscriptions', 'subscriptions.channel_id', '=', 'channels.id')
            ->where('subscriptions.user_id', $u->id)->orderBy('channels.title')->get(['channels.*']);
        if ($list->isEmpty()) {
            return ["📡 You don't follow any channels yet.\n\nTap Follow a channel and pick one from your Telegram. Its signals are copied for you, first into your free practice account.",
                [['➕ Follow a channel' => 'm:follow'], ['🌐 Open the app' => Bot::app('/app/channels')]]];
        }
        $week = DB::table('signals')->whereIn('channel_id', $list->pluck('id'))->where('status', 'parsed')->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('channel_id, count(*) n')->groupBy('channel_id')->pluck('n', 'channel_id');
        $lines = ['📡 Your channels', ''];
        $buttons = [];
        foreach ($list as $i => $c) {
            $r = $rules[$c->id] ?? null;
            $on = $r && $r->enabled;
            $lines[] = ($i + 1).'. '.self::title($c).' · '.($on ? '✅ copying' : '⏸ paused').($r ? ' · '.self::styleName($r) : '')
                .' · '.((int) ($week[$c->id] ?? 0)).' signals this week';
            $buttons[] = ['⚙️ '.self::short(self::title($c)) => 'ch:'.$c->id];
        }
        $lines[] = '';
        $lines[] = 'Tap a channel to pause it, change how much it trades, or stop following it.';
        $buttons[] = ['➕ Follow a channel' => 'm:follow'];
        $buttons[] = ['🌐 Manage in the app' => Bot::app('/app/channels')];

        return [implode("\n", $lines), $buttons];
    }

    public function channel(User $u, Channel $c): array
    {
        $r = CopyRule::where('user_id', $u->id)->where('channel_id', $c->id)->first();
        if (! $r) {
            return [self::title($c).' has no copy settings yet. Set it up in the app.', [['🌐 Open the app' => Bot::app('/app/channels')]]];
        }
        $b = BrokerAccount::find($r->broker_account_id);
        $style = Presets::styleOf($r->toArray());
        $ask = (bool) (($r->limits ?? [])['confirm_first'] ?? false);
        $mode = ['paper' => 'practice', 'live' => 'real trades', 'shadow' => 'watch only, no trades'][$r->mode] ?? $r->mode;
        $text = implode("\n", [
            '📡 '.self::title($c), '',
            'Copying: '.($r->enabled ? '✅ On' : '⏸ Paused'),
            'Style: '.self::styleName($r).(isset(Presets::STYLES[$style]) ? ' ('.Presets::STYLES[$style]['blurb'].')' : ''),
            'Goes to: '.($b?->label ?: 'your account')." ({$mode})",
            'Ask me before each trade: '.($ask ? '✅ Yes' : 'No'),
            '', 'Tap a style to change how much each signal trades.',
        ]);
        $styles = [];
        foreach (['careful', 'balanced', 'bold'] as $s) {
            $styles[($style === $s ? '● ' : '').Presets::STYLES[$s]['label']] = "cs:{$c->id}:{$s}";
        }

        return [$text, [
            [$r->enabled ? '⏸ Pause this channel' : '▶️ Copy this channel' => "ce:{$c->id}:".($r->enabled ? 0 : 1)],
            $styles,
            [($ask ? '🙋 Ask me first: on' : '🙋 Ask me first: off') => "cq:{$c->id}:".($ask ? 0 : 1)],
            ['🗑 Stop following' => "cu:{$c->id}", '⬅️ Back' => 'm:channels'],
        ]];
    }

    public function plan(User $u): array
    {
        $p = $this->accounts->plan($u);
        $lines = ['💳 Your plan', ''];
        if ($badges = \App\Pipstream\Badges::line($u)) {
            array_push($lines, $badges, '');
        }
        if ($p['founding_member']) {
            array_push($lines, '🏅 Founding Member'.($p['founding'] ? " #{$p['founding']}" : ''),
                'Your founding membership is active: Pro features at no cost for as long as PipStream runs the service. Nothing to pay, no expiry date.');
            $buttons = [['🏅 Founding Member Offer' => Bot::app('/founding-terms')], ['🌐 Open PipStream' => Bot::app()]];
        } elseif ($p['lifetime']) {
            array_push($lines, '🏅 Lifetime member', 'Free for life, with every Pro feature.');
            $buttons = [['🌐 Open PipStream' => Bot::app()]];
        } elseif ($p['tier'] === 'premium') {
            $lines[] = ($p['id'] === 'max' ? '💎' : '⭐')." {$p['name']} member";
            if ($p['until']) {
                $lines[] = ($p['days_left'] > 0 ? 'Renews on ' : 'Ended on ').$p['until']->format('j M Y');
            }
            $buttons = [['💳 Plan and billing in the app' => Bot::app('/app/billing')]];
        } else {
            $lines[] = $p['status'] === 'trialing' ? 'Free trial' : 'Free plan';
            $lines[] = $p['days_left'] !== null
                ? ($p['days_left'] > 0 ? "{$p['days_left']} day".($p['days_left'] === 1 ? '' : 's').' left on your free trial.' : 'Your free trial has ended.')
                : 'Practice trading with no time limit.';
            // paid plans (set in Admin → Plans & pricing). US dollars is the price; an estimate in the customer's currency, if picked
            foreach (\App\Models\Plan::where('public', true)->where('price_cents', '>', 0)->orderBy('sort_order')->get() as $paid) {
                $usd = $paid->price_cents / 100;
                $local = $u->price_currency ? \App\Pipstream\Pricing::convert($usd, $u->price_currency) : null;
                $lines[] = "{$paid->name}: US$".self::n($usd).' a '.($paid->interval ?? 'month').($local ? " (≈ {$u->price_currency} ".number_format($local, $local < 100 ? 1 : 0).')' : '')
                    .($paid->max_channels ? " · {$paid->max_channels} channels" : '').($paid->max_live_accounts !== null ? " · {$paid->max_live_accounts} live accounts" : '');
            }
            // paid plans open to new members in stages until payments are switched on
            $buttons = [[(app(\App\Pipstream\Billing\BillingService::class)->checkoutAvailable() ? '⭐ Upgrade in the app' : '🎟️ Get early access') => Bot::app('/app/billing')]];
        }
        $lines[] = '';
        $lines[] = 'Live trading with real money: '.($p['limits']['live'] ? '✅ Included' : 'Pro and Max');
        $lines[] = "Broker accounts: {$p['usage']['brokers']} of {$p['limits']['brokers']} · Channels: {$p['usage']['channels']}"
            .($p['limits']['channels'] !== null ? " of {$p['limits']['channels']}" : ' (no limit)');

        return [implode("\n", $lines), $buttons];
    }

    /** Bot settings. Short on purpose: the email is masked and the rest is one tap away. */
    public function settings(User $u, object $chat): array
    {
        return [implode("\n", ['⚙️ Bot settings', '',
            'Trade alerts: '.($chat->trade_alerts ? '✅ On' : '🔕 Off'),
            'Daily summary (evening): '.($chat->daily_summary ? '✅ On' : '🔕 Off'),
            'Security alerts: ✅ Always on',
            '', 'Connected to '.self::maskEmail((string) $u->email)]), [
                [($chat->trade_alerts ? '🔕 Trade alerts off' : '🔔 Trade alerts on') => 'st:trade:'.($chat->trade_alerts ? 0 : 1),
                    ($chat->daily_summary ? '🔕 Daily summary off' : '🔔 Daily summary on') => 'st:daily:'.($chat->daily_summary ? 0 : 1)],
                ['🔐 Security' => 'm:security', '✍️ Feedback' => 'm:feedback'],
                ['🔌 Disconnect this chat' => 'st:unlink', '🌐 More in the app' => Bot::app('/app/settings')],
            ]];
    }

    public static function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $n = mb_strlen($name);
        $shown = $n <= 2 ? mb_substr($name, 0, 1).'•' : mb_substr($name, 0, 1).str_repeat('•', min(5, $n - 2)).mb_substr($name, -1);

        return $domain !== '' ? "{$shown}@{$domain}" : $shown;
    }

    /** The activity log (app: Activity): what happened to each recent signal. Own signals only (History::scope). */
    public function activity(User $u): array
    {
        $signals = \App\Pipstream\History::filtered($u->id, [])->orderByDesc('s.created_at')->limit(8)
            ->get(['s.id', 's.channel_id', 's.message_id', 's.edit_version', 's.status', 's.kind', 's.symbol', 's.side', 's.reason', 's.payload', 's.trace_id', 's.created_at']);
        $rows = \App\Pipstream\History::rows($u->id, $signals);
        if (! $rows) {
            return ["🧾 Activity log\n\nNothing yet. Each post PipStream reads from your channels shows up here, with what happened to it: filled, skipped (and why), refused or no answer.",
                [['📡 My channels' => 'm:channels'], ['🌐 Activity in the app' => Bot::app('/app/activity')]]];
        }
        $lines = ['🧾 Activity log · latest signals', ''];
        $buttons = [];
        $row = [];
        foreach ($rows as $i => $r) {
            $what = $r['kind'] === 'open' || ! $r['kind'] ? trim(strtoupper((string) $r['side']).' '.$r['symbol']) : ucfirst((string) $r['kind']).' '.$r['symbol'];
            $lines[] = ($i + 1).'. '.(self::OUTCOME[$r['outcome']] ?? $r['outcome']).' · '.trim($what ?: 'post');
            $lines[] = '    '.self::short((string) ($r['channel'] ?? 'channel'), 30).' · '.\Illuminate\Support\Carbon::parse($r['at'])->diffForHumans()
                .($r['accounts'] ? ' · '.collect($r['accounts'])->map(fn ($a) => $a['kind'] === 'practice' ? 'Practice' : ($a['label'] ?: 'broker'))->unique()->implode(', ') : '');
            if ($r['reason'] && in_array($r['outcome'], ['skipped', 'failed', 'partial'], true)) {
                $lines[] = '    '.self::short((string) $r['reason'], 90);
            }
            $row['🔎 '.($i + 1)] = 'tr:'.$r['id'];
            if (count($row) === 4) {
                $buttons[] = $row;
                $row = [];
            }
        }
        if ($row) {
            $buttons[] = $row;
        }
        $lines[] = '';
        $lines[] = 'Tap a number to see that signal step by step.';
        $buttons[] = ['🔄 Refresh' => 'm:activity', '🌐 Full log in the app' => Bot::app('/app/activity')];

        return [implode("\n", $lines), $buttons];
    }

    /** One signal, stage by stage (app: Activity → a signal). Null when it isn't this customer's. */
    public function trace(User $u, string $signalId): ?array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $signalId) || ! \App\Pipstream\History::visible($u->id, $signalId)) {
            return null;
        }
        $story = app(\App\Http\Controllers\DetailController::class)->story($u->id, $signalId) ?? [];
        $stages = \App\Pipstream\History::stages($u->id, $signalId, $story);
        $icon = ['done' => '✅', 'stopped' => '⛔', 'failed' => '❌', 'unknown' => '⚠️', 'waiting' => '⏳', 'none' => '➖'];
        $lines = ['🔎 Signal trace', ''];
        foreach ($stages as $st) {
            $lines[] = ($icon[$st['status']] ?? '•').' '.$st['label'].(isset($st['ms']) && $st['ms'] !== null ? ' ('.self::ms((int) $st['ms']).')' : '');
            if (! empty($st['detail'])) {
                $lines[] = '    '.self::short((string) $st['detail'], 160);
            }
        }
        $lines[] = '';
        $lines[] = 'Recorded by PipStream as it happened. Anything not recorded is shown as not recorded, never guessed.';

        return [implode("\n", $lines), [
            ['🚩 Report a problem with this' => 'fb:problem:'.$signalId],
            ['⬅️ Activity' => 'm:activity', '🌐 Open in the app' => Bot::app('/app/activity/'.$signalId)],
        ]];
    }

    /** Recent sign-ins and a way out (app: Settings → Security). */
    public function security(User $u): array
    {
        $active = DB::table('login_sessions')->where('user_id', $u->id)->whereNull('ended_at')->count();
        $outcome = ['success' => '✅ Signed in', 'failed' => '❌ Wrong password', 'challenged' => '🔢 Code asked', 'code_failed' => '❌ Wrong code', 'blocked' => '⛔ Blocked'];
        $lines = ['🔐 Security', '', "Signed in right now on {$active} device".($active === 1 ? '' : 's').'.',
            'Two-step sign-in: '.($u->two_factor_email_at ? '✅ On' : 'Off (turn it on in the app)'), '', 'Recent sign-ins:'];
        $hist = \App\Pipstream\Security\LoginSessions::history($u, 5);
        foreach ($hist as $h) {
            $lines[] = ($outcome[$h['outcome']] ?? $h['outcome']).' · '.\Illuminate\Support\Carbon::parse($h['at'])->diffForHumans()
                .' · '.trim(implode(' ', array_filter([$h['browser'], $h['os'] ? 'on '.$h['os'] : null])) ?: 'unknown device')
                .($h['place'] ? ' · near '.$h['place'] : '');
        }
        if (! $hist) {
            $lines[] = 'None recorded yet.';
        }
        $lines[] = '';
        $lines[] = "Don't recognise one? Tap Sign out everywhere, then choose a new password.";

        return [implode("\n", $lines), [
            ['🔒 Sign out everywhere' => 'sec:lock'],
            ['🌐 Security in the app' => Bot::app('/app/security')],
        ]];
    }

    /** Send feedback (app: Send feedback). A person reads every message. */
    public function feedback(): array
    {
        return ["✍️ Send feedback\n\nWhat would you like to tell us? Pick one, then type your message. A person reads every message.\n\nFeedback is never a condition of your plan or founding membership.",
            [['🐞 Something is wrong' => 'fb:problem', '💡 An idea' => 'fb:idea', '🙌 Praise' => 'fb:praise']]];
    }

    public function help(): array
    {
        return [implode("\n", ['💬 Need help?', '',
            'Just type your question here. Our team reads every message and replies in this chat.', '',
            'You can also:',
            '• 📊 Status: check PipStream is working (system health)',
            '• 🧾 Activity: see what happened to each signal, step by step',
            '• Forward me a post from a signal channel to see how PipStream reads it',
            '• Type /ping to check your MetaTrader is answering right now',
            '• /feedback to send an idea or report a problem, /security for your sign-ins', '',
            'Adding a broker, real-money accounts and charts are in the app.', '',
            self::RISK]),
            [['🧪 Test a signal post' => 'm:test', '✍️ Feedback' => 'm:feedback'], ['🏖 Sandbox in the app' => Bot::app('/app/sandbox')], ['📖 Setup guide' => Bot::app('/guide'), '⚠️ Risk disclosure' => Bot::app('/risk')], ['🌐 Open PipStream' => Bot::app()]]];
    }

    public function test(): array
    {
        return ["🧪 Test a signal\n\nIn Telegram, open a signal channel, press and hold a post, tap Forward and pick this chat (PipStream bot).\n\nI'll show you how PipStream reads it: buy or sell, the price, stop loss and take profit. Nothing is traded.\n\nTo practise end to end with a channel of your own and a Practice or demo account, open the Sandbox in the app.",
            [['🏖 Open the Sandbox' => Bot::app('/app/sandbox')]]];
    }

    // ---------------------------------------------------------------- helpers
    public static function title(object $c): string
    {
        return (string) ($c->title ?: ($c->username ? '@'.$c->username : 'Channel'));
    }

    public static function short(string $s, int $n = 28): string
    {
        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
    }

    public static function styleName(CopyRule $r): string
    {
        $s = Presets::styleOf($r->toArray());

        return Presets::STYLES[$s]['label'] ?? 'Custom';
    }

    public static function money(float $v): string
    {
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs($v), 2);
    }

    public static function n($v): string
    {
        return $v === null ? '' : rtrim(rtrim(number_format((float) $v, 5, '.', ''), '0'), '.');
    }

    /** One line for a parsed signal, e.g. "BUY XAUUSD · entry 2348–2350 · SL 2340 · TP 2360 / 2375". */
    public static function signalLine(array $s): string
    {
        $e = $s['entry'] ?? null;
        $entry = null;
        if ($e) {
            $entry = isset($e['from'], $e['to']) && $e['from'] !== null ? self::n($e['from']).'–'.self::n($e['to'])
                : (isset($e['price']) && $e['price'] !== null ? self::n($e['price']) : null);
            if ($entry && in_array($e['type'] ?? '', ['limit', 'stop'], true)) {
                $entry .= " ({$e['type']} order)";
            }
        }
        $kind = $s['kind'] ?? 'open';
        if ($kind === 'modify') {
            return ($s['move_sl_to_entry'] ?? false) ? 'Move stop loss to entry' : trim('Update '.(isset($s['new_sl']) ? 'SL '.self::n($s['new_sl']).' ' : '').(isset($s['new_tp']) ? 'TP '.self::n($s['new_tp']) : ''));
        }
        if ($kind === 'close') {
            return 'Close '.(($s['close_fraction'] ?? 1) < 1 ? round($s['close_fraction'] * 100).'% of ' : '').($s['symbol'] ?? 'the trade');
        }

        return trim(strtoupper((string) ($s['side'] ?? '')).' '.($s['symbol'] ?? ''))
            .($entry ? ' · entry '.$entry : ' · at market price')
            .(isset($s['sl']) && $s['sl'] !== null ? ' · SL '.self::n($s['sl']) : '')
            .(! empty($s['tps']) ? ' · TP '.implode(' / ', array_map([self::class, 'n'], $s['tps'])) : '');
    }
}
