<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BrokerAccount;
use App\Models\Channel;
use App\Models\CopyRule;
use App\Pipstream\Accounts;
use App\Pipstream\Algorithm;
use App\Pipstream\Billing\Entitlements;
use App\Pipstream\Bot\Bot;
use App\Pipstream\Bus;
use App\Pipstream\ChannelTest;
use App\Pipstream\LiveGate;
use App\Pipstream\Presets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $rules = $u->copyRules()->get()->keyBy('channel_id');
        $channels = Channel::join('subscriptions', 'subscriptions.channel_id', '=', 'channels.id')
            ->where('subscriptions.user_id', $u->id)->select('channels.*')->orderBy('channels.title')->get();
        $since = now()->subDays(7);
        $stats = DB::table('signals')->whereIn('channel_id', $channels->pluck('id'))->where('created_at', '>=', $since)
            ->selectRaw("channel_id, count(*) filter (where status='parsed') as parsed, max(created_at) as last_at")
            ->groupBy('channel_id')->get()->keyBy('channel_id');

        return ['channels' => $channels->map(fn ($c) => [
            'id' => $c->id, 'title' => $c->title, 'username' => $c->username,
            'signals_7d' => (int) ($stats[$c->id]->parsed ?? 0), 'last_signal_at' => $stats[$c->id]->last_at ?? null,
            'rule' => isset($rules[$c->id]) ? $this->rule_out($rules[$c->id]) : null,
        ])];
    }

    private function rule_out(CopyRule $rule): array
    {
        return ['enabled' => $rule->enabled, 'mode' => $rule->mode, 'style' => Presets::styleOf($rule->toArray()),
            'broker_account_id' => $rule->broker_account_id, 'max_lot' => $rule->max_lot, 'fixed_lots' => $rule->fixed_lots,
            'risk_pct' => $rule->risk_pct, 'stake' => $rule->stake, 'limits' => $rule->limits];
    }

    public function follow(Request $r, Accounts $accounts)
    {
        $data = $r->validate(['channels' => ['required', 'array', 'min:1', 'max:30'],
            'channels.*.tg_chat_id' => ['required', 'integer'], 'channels.*.title' => ['nullable', 'string', 'max:200'],
            'channels.*.username' => ['nullable', 'string', 'max:100']]);
        $acc = $r->user()->telegramAccounts()->where('status', 'active')->whereNotNull('session_ciphertext')->firstOrFail();
        // a channel limit applies only when the plan sets one (Admin → Plans & pricing)
        if (($max = app(Entitlements::class)->limit($r->user(), 'channels')) !== null) {
            $have = DB::table('subscriptions')->where('user_id', $r->user()->id)->pluck('channel_id')->all();
            $new = collect($data['channels'])->pluck('tg_chat_id')->map(fn ($id) => (int) $id)
                ->diff(DB::table('channels')->whereIn('id', $have)->pluck('tg_chat_id')->map(fn ($id) => (int) $id))->count();
            abort_if(count($have) + $new > $max, 402, "Your plan allows {$max} channel(s).");
        }
        $out = [];
        foreach ($data['channels'] as $c) {
            $out[] = $accounts->follow($r->user(), $acc, (int) $c['tg_chat_id'], $c['title'] ?? null, $c['username'] ?? null)->id;
        }

        return ['followed' => $out];
    }

    public function unfollow(Request $r, Channel $channel, Accounts $accounts)
    {
        $accounts->unfollow($r->user(), $channel);

        return ['ok' => true];
    }

    public function styles()
    {
        return ['styles' => collect(Presets::STYLES)->map(fn ($p, $k) => ['id' => $k, 'label' => $p['label'], 'blurb' => $p['blurb'],
            'risk_pct' => $p['risk_pct'] ?? null, 'max_open' => $p['limits']['max_open_trades']])->values()];
    }

    public function rule(Request $r, Channel $channel, Bus $bus)
    {
        $u = $r->user();
        abort_unless(DB::table('subscriptions')->where(['user_id' => $u->id, 'channel_id' => $channel->id])->exists(), 404);
        $data = $r->validate([
            'style' => ['required', Rule::in(array_keys(Presets::STYLES))],
            'enabled' => ['boolean'],
            'broker_account_id' => ['nullable', 'string'],
            'live' => ['boolean'],
            'confirm_live' => ['boolean'],
            'fixed_lots' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'max_lot' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'max_daily_loss' => ['nullable', 'numeric', 'min:0'],
            'stake' => ['nullable', 'numeric', 'min:0.35', 'max:1000'],
            'confirm_first' => ['sometimes', 'boolean'],
            // signals in pieces: buy on "BUY NOW" with a safety SL, the channel's SL/TP post fills in the rest
            'enter_on_now' => ['sometimes', 'boolean'],
            'safety_sl_pips' => ['sometimes', 'nullable', 'numeric', 'min:10', 'max:2000'],
            'be_plus_pips' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:500'],
            // trade management the copier does on its own
            'be_after_tp1' => ['sometimes', 'boolean'],
            'trail_pips' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:5000'],
            'close_on_delete' => ['sometimes', 'boolean'],
            'max_entry_pips' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:5000'],
            'ignore_channel_lots' => ['sometimes', 'boolean'],
            // "Bank half, protect the rest": see engine/src/pipstream/services/risk_engine/strategy.py
            'strategy' => ['sometimes', 'nullable', Rule::in(['bank_half'])],
            'use_tps' => ['sometimes', 'boolean'],
            'hold_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:72'],
            // the customer's own protection settings (shown up front in the channel's Copy settings)
            'require_sl' => ['sometimes', 'boolean'],
            'max_open_trades' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $broker = $data['broker_account_id'] ?? null
            ? $u->brokerAccounts()->findOrFail($data['broker_account_id'])
            : $u->brokerAccounts()->where('connector', 'paper')->firstOrFail();
        $rule = CopyRule::firstOrNew(['user_id' => $u->id, 'channel_id' => $channel->id]);
        // Changing only the style (no "live" sent) keeps a rule that already copies to this broker live.
        $wantLive = array_key_exists('live', $data)
            ? (bool) $data['live']
            : $rule->exists && $rule->mode === 'live' && $rule->broker_account_id === $broker->id;
        $live = $wantLive && $broker->connector !== 'paper';
        $already = $rule->exists && $rule->mode === 'live' && $rule->broker_account_id === $broker->id;
        if ($live && ! $this->isDemo($broker)) {
            // read fresh by Entitlements: never trust a cached plan for live money
            abort_unless(app(Entitlements::class)->allows($u, 'live'), 402, 'Copying into a real-money account needs Pro or Max.');
            if ($broker->connector !== 'ea_bridge') {
                \App\Pipstream\LiveGate::assertWithinLimit($broker);   // EA accounts are counted when their login is confirmed
            }
        }
        if ($live) {
            $this->confirmLive($r, $broker, $already, (bool) ($data['confirm_live'] ?? false));
        }
        $old = (array) ($rule->limits ?? []);
        $strategy = array_key_exists('strategy', $data) ? $data['strategy'] : ($old['strategy'] ?? null);
        if ($strategy && ! Algorithm::allowed($u)) {
            abort_if(! empty($data['strategy']), 403, 'This strategy is still being tested and is not open yet. Your channel is copied as posted.');
            $strategy = null;
        }
        if ($strategy) {
            // it closes one of two equal trades, so it needs a size that splits: 0.02 lots or more
            abort_unless(in_array($broker->connector, ['paper', 'ea_bridge'], true), 422,
                '"Bank half, protect the rest" works on Practice and on MetaTrader with the PipStream EA.');
            $data['style'] = 'fixed';
            $data['fixed_lots'] = (float) ($data['fixed_lots'] ?? max((float) $rule->fixed_lots, 0.02));
            abort_if($data['fixed_lots'] < 0.02, 422, 'Use at least 0.02 lots, so half can be closed and half can keep running.');
            abort_if(! empty($data['max_lot']) && $data['max_lot'] < $data['fixed_lots'], 422, 'The largest size for one signal is smaller than your trade size.');
        }
        $preset = Presets::apply($data['style'], $data);
        // "Ask me before each trade" (answered in the PipStream bot) survives a style change
        $ask = array_key_exists('confirm_first', $data) ? (bool) $data['confirm_first'] : (bool) (($rule->limits ?? [])['confirm_first'] ?? false);
        abort_if($ask && ! Bot::chatOf($u), 422, 'Connect Telegram alerts first (Settings): that is where PipStream asks you.');
        if ($ask) {
            $preset['limits']['confirm_first'] = true;
        }
        // like "ask me first", these survive a change of style
        if ($strategy) {
            $preset['limits']['strategy'] = $strategy;
            // trades opened before it was turned on (or on another account) are never closed by its clock
            $same = ($old['strategy'] ?? null) === $strategy && $rule->broker_account_id === $broker->id;
            $preset['limits']['strategy_since'] = $same ? ($old['strategy_since'] ?? 0) : now()->timestamp;
            unset($old['trail_pips'], $data['trail_pips']);   // its stop loss moves once, to the entry
        } elseif (isset($old['strategy_ended']) && $rule->broker_account_id === $broker->id) {
            $preset['limits'] += array_intersect_key($old, ['strategy_ended' => 1, 'strategy_since' => 1]);
        }
        if (array_key_exists('close_on_delete', $data)) {
            $data['on_delete'] = $data['close_on_delete'] ? 'close' : null;
        }
        foreach (['enter_on_now', 'safety_sl_pips', 'be_plus_pips', 'be_after_tp1', 'trail_pips', 'on_delete', 'max_entry_pips', 'ignore_channel_lots', 'use_tps', 'hold_hours'] as $k) {
            $v = array_key_exists($k, $data) ? $data[$k] : ($old[$k] ?? null);
            if ($v === null || $v === false || (in_array($k, ['trail_pips', 'max_entry_pips'], true) && (float) $v <= 0)) {
                continue;
            }
            $preset['limits'][$k] = match ($k) {
                'enter_on_now', 'be_after_tp1', 'ignore_channel_lots', 'use_tps' => true,
                'on_delete' => 'close',
                default => (float) $v,
            };
        }
        // stop-loss requirement, open-trade cap and daily loss limit also survive a change of style
        $requireSl = array_key_exists('require_sl', $data) ? (bool) $data['require_sl'] : (($old['require_sl'] ?? true) !== false);
        if (! $requireSl) {
            $preset['limits']['require_sl'] = false;
        }
        $maxOpen = array_key_exists('max_open_trades', $data) ? $data['max_open_trades'] : ($old['max_open_trades_custom'] ?? null);
        if ($maxOpen) {
            $preset['limits']['max_open_trades'] = (int) $maxOpen;
            $preset['limits']['max_open_trades_custom'] = (int) $maxOpen;
        }
        $maxLot = array_key_exists('max_lot', $data) ? $data['max_lot'] : ($old['max_lot_custom'] ?? null);
        if ($maxLot) {
            $preset['max_lot'] = (float) $maxLot;
            $preset['limits']['max_lot_custom'] = (float) $maxLot;
        }
        if (! array_key_exists('max_daily_loss', $data) && isset($old['max_daily_loss'])) {
            $preset['limits']['max_daily_loss'] = (float) $old['max_daily_loss'];
        }
        $rule->fill($preset + [
            'broker_account_id' => $broker->id, 'enabled' => $data['enabled'] ?? true,
            'mode' => $broker->connector === 'paper' ? 'paper' : ($live ? 'live' : 'shadow'),
            'tp_split' => 'equal', 'filters' => $rule->filters ?? []])->save();
        $bus->publish('config.changed', ['entity' => 'copy_rule', 'entity_id' => $rule->id]);

        return ['rule' => $this->rule_out($rule->fresh())];
    }

    /**
     * The Practice / Live switch: send every channel's trades to one account. Only the account
     * changes: trade size, stops, limits and on/off stay as the customer set them, and channels on
     * "watch only" stay that way. Real money asks first, exactly like a single channel does.
     */
    public function switchAccount(Request $r, Bus $bus)
    {
        $u = $r->user();
        $data = $r->validate(['broker_account_id' => ['required', 'string'], 'confirm_live' => ['boolean']]);
        $broker = $u->brokerAccounts()->where('enabled', true)->findOrFail($data['broker_account_id']);
        $paper = $broker->connector === 'paper';
        $rules = $u->copyRules()->where('mode', '!=', 'shadow')
            ->whereIn('channel_id', DB::table('subscriptions')->where('user_id', $u->id)->select('channel_id'))->get();
        abort_if($rules->isEmpty(), 422, 'Pick a channel to copy first.');
        abort_if(! in_array($broker->connector, ['paper', 'ea_bridge'], true)
            && $rules->contains(fn ($x) => (($x->limits ?? [])['strategy'] ?? null) === 'bank_half'), 422,
            'One of your channels uses a strategy that only works with Practice or MetaTrader with PipStream on a chart.');
        if (! $paper) {
            if (! $this->isDemo($broker)) {
                abort_unless(app(Entitlements::class)->allows($u, 'live'), 402, 'Copying into a real-money account needs Pro or Max.');
                if ($broker->connector !== 'ea_bridge') {
                    LiveGate::assertWithinLimit($broker);
                }
            }
            $already = $rules->every(fn ($x) => $x->mode === 'live' && $x->broker_account_id === $broker->id);
            $this->confirmLive($r, $broker, $already, (bool) ($data['confirm_live'] ?? false));
        }
        $moved = DB::transaction(fn () => $rules->filter(function ($rule) use ($broker, $paper) {
            $limits = (array) ($rule->limits ?? []);
            if ($rule->broker_account_id !== $broker->id && ($limits['strategy'] ?? null) === 'bank_half') {
                $limits['strategy_since'] = now()->timestamp;   // its timer must not touch trades already on that account
            }
            $rule->fill(['broker_account_id' => $broker->id, 'mode' => $paper ? 'paper' : 'live', 'limits' => $limits]);

            return $rule->isDirty(['broker_account_id', 'mode']) && $rule->save();
        }));
        foreach ($moved as $rule) {
            $bus->publish('config.changed', ['entity' => 'copy_rule', 'entity_id' => $rule->id]);
        }
        if ($moved->isNotEmpty()) {
            AuditLog::record($u->id, 'copy_account_switched', 'broker_account', $broker->id, ['channels' => $moved->count(), 'practice' => $paper]);
        }

        return ['moved' => $moved->count(), 'trading' => \App\Pipstream\Trading::overview($u)];
    }

    private function followed(Request $r, Channel $channel): void
    {
        abort_unless(DB::table('subscriptions')->where(['user_id' => $r->user()->id, 'channel_id' => $channel->id])->exists(), 404);
    }

    /** Start a self-test: a one-time code for the customer to post in this channel. */
    public function startTest(Request $r, Channel $channel, ChannelTest $tests)
    {
        $this->followed($r, $channel);
        $place = (bool) ($r->validate(['place' => ['sometimes', 'boolean']])['place'] ?? false);
        abort_unless(RateLimiter::attempt("channel-test:{$r->user()->id}", 10, fn () => true, 600), 429,
            'That is a lot of tests. Try again in a few minutes.');
        $t = $tests->start($r->user(), $channel, $place);
        AuditLog::record($r->user()->id, $place ? 'channel_test_place' : 'channel_test', 'channel', $channel->id);

        return ['test' => $tests->present($t, $channel), 'sample' => $tests->sample()];
    }

    public function test(Request $r, Channel $channel, string $test, ChannelTest $tests)
    {
        $this->followed($r, $channel);
        $t = $tests->get($r->user(), $test);
        abort_unless($t && $t['channel_id'] === $channel->id, 404);

        return ['test' => $tests->present($t, $channel)];
    }

    /** Everything that has to be right for this channel to copy, checked now, plus its latest posts. */
    public function check(Request $r, Channel $channel)
    {
        $this->followed($r, $channel);
        $u = $r->user();
        $p = config('pipstream.stream_prefix', 'ps');
        $redis = rescue(fn () => app(Bus::class)->redis()->client(), null, false);
        $beat = $redis ? rescue(fn () => $redis->get("{$p}:health:intake"), null, false) : null;
        $engine = $beat && microtime(true) - (float) $beat < 30;
        $mine = $u->telegramAccounts()->orderByDesc('created_at')->first();
        $reader = DB::table('channel_readers')->join('telegram_accounts', 'telegram_accounts.id', '=', 'channel_readers.telegram_account_id')
            ->where('channel_readers.channel_id', $channel->id)->where('telegram_accounts.status', 'active')
            ->whereNotNull('telegram_accounts.session_ciphertext')->exists();
        $rule = $u->copyRules()->where('channel_id', $channel->id)->first();
        $broker = $rule ? $u->brokerAccounts()->find($rule->broker_account_id) : null;
        $billing = $u->billing()->with('plan')->first();
        $last = DB::table('signals')->where('channel_id', $channel->id)->max('created_at');
        $paused = (bool) $u->kill_switch;

        $checks = [
            ['id' => 'telegram', 'ok' => (bool) $mine?->isLinked(), 'label' => 'Your Telegram is connected',
                'detail' => $mine?->isLinked() ? null : 'Connect Telegram again in Settings.'],
            ['id' => 'reader', 'ok' => $reader, 'label' => 'PipStream is reading this channel',
                'detail' => $reader ? null : 'No connected Telegram account is reading it. Reconnect Telegram, then follow the channel again.'],
            ['id' => 'engine', 'ok' => $engine, 'label' => 'The copier is running',
                'detail' => $engine ? null : 'Our signal reader is not answering right now. We have been alerted; try again shortly.'],
            ['id' => 'copy', 'ok' => $rule && $rule->enabled && ! $paused, 'label' => 'Copying is on for this channel',
                'detail' => ! $rule || ! $rule->enabled ? 'Turn on "Copy this channel" below.' : ($paused ? 'You paused all copying on Home.' : null)],
            ['id' => 'broker', 'ok' => (bool) $broker?->enabled, 'label' => $broker ? 'Trades go to '.$broker->label.match ($rule->mode) {
                'live' => ' (live)', 'shadow' => ' (watch only)', default => ''
            } : 'A broker account is chosen',
                'detail' => $broker?->enabled ? ($rule->mode === 'shadow' ? 'Watch only: signals are recorded, no orders are placed.' : null) : 'Pick where trades go below.'],
            ['id' => 'plan', 'ok' => (bool) $billing?->isEntitled(), 'label' => 'Your plan is active',
                'detail' => $billing?->isEntitled() ? null : 'Renew under Plan and billing to keep copying.'],
        ];
        $recent = DB::table('signals')->where('channel_id', $channel->id)->orderByDesc('created_at')->limit(8)
            ->get(['id', 'status', 'kind', 'reason', 'payload', 'created_at'])->map(function ($s) {
                $pl = json_decode($s->payload, true) ?: [];

                return ['id' => $s->id, 'status' => $s->status, 'at' => $s->created_at,
                    'posted_at' => $pl['source']['posted_at'] ?? null, 'text' => mb_strimwidth($pl['raw_text'] ?? '', 0, 140, '…'),
                    'read_as' => $s->status === 'parsed' ? ChannelTest::summary($pl) : 'Not copied: '.\App\Pipstream\IgnoredPost::explain((string) $s->reason)['title']];
            });

        return ['checks' => $checks, 'ok' => collect($checks)->every('ok'), 'last_post_at' => $last, 'recent' => $recent,
            'can_place' => (bool) $broker?->enabled && $rule?->mode !== 'shadow',
            'place_live' => $rule?->mode === 'live'];
    }

    /** Demo broker accounts (as the terminal itself reports) can be copied into on any plan. */
    private function isDemo(BrokerAccount $b): bool
    {
        return LiveGate::kind(LiveGate::state($b)) === 'demo';
    }

    /**
     * Real money needs an explicit yes. Without confirm_live the answer is 409 with the account
     * details, so the app can ask "Copy into real account 123 at Exness?" and send it again.
     * MetaTrader (EA): confirmed per login, so a terminal that switches to another real account
     * stops opening trades until confirmed again. Other brokers: confirmed when a channel goes live.
     */
    private function confirmLive(Request $r, BrokerAccount $broker, bool $already, bool $confirmed): void
    {
        $ask = fn (string $msg, array $account) => abort(response()->json(
            ['message' => $msg, 'needs_live_confirm' => true, 'account' => $account], 409));
        if ($broker->connector !== 'ea_bridge') {
            if (! $already && ! $confirmed) {
                $ask("Copy into {$broker->label} with real money? Every signal becomes a real order.", LiveGate::describe($broker, null));
            }

            return;
        }
        $state = LiveGate::state($broker);
        $kind = LiveGate::kind($state);
        if ($kind === 'demo' || LiveGate::confirmedFor($broker, $state)) {
            return;
        }
        if ($kind === 'unknown') {
            // keep an existing live rule (say a style change while MetaTrader is closed): the EA
            // still refuses real-money trades until this login is confirmed
            abort_unless($already, 422, 'PipStream can\'t see this MetaTrader right now, so it can\'t tell a demo from a real-money account. '
                .'Open MetaTrader with PipStream on a chart, wait for "Connected", then turn on live.');

            return;
        }
        if (! $confirmed) {
            $who = trim(($state['company'] ?? '').' '.($state['login'] ?? ''));
            $ask("This is a real-money account ({$who}). Copy signals into it with real money?", LiveGate::describe($broker, $state));
        }
        LiveGate::confirm($broker, $state, $r->user()->id);
    }
}
