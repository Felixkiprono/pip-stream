<?php

namespace App\Pipstream;

use App\Models\Channel;
use App\Models\User;
use App\Notifications\Connected;
use App\Notifications\TradeAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** What Laravel does with each engine event it consumes. */
class EventHandler
{
    public function __invoke(array $event): void
    {
        $p = $event['payload'];
        match ($event['topic']) {
            'tg.login.status' => $this->tgStatus($p),
            'trade.executed', 'trade.failed' => $this->trade($p, $event['trace_id'] ?? null),
            'trade.closed' => $this->closed($p),
            'risk.limit_hit' => $this->limit($p),
            'signal.rejected' => Log::info('signal rejected', ['channel_id' => $p['channel_id'] ?? null, 'reason' => $p['reason'] ?? null]),
            default => null,
        };
    }

    private function tgStatus(array $p): void
    {
        TelegramLink::remember($p);
        // "Your Telegram is connected": once per account per day, however many times the event replays
        if (($p['status'] ?? null) === 'linked' && ! empty($p['user_id']) && ! empty($p['telegram_account_id'])
            && Cache::add("mail:tg-linked:{$p['telegram_account_id']}", 1, now()->addDay())
            && ($u = $this->user($p['user_id']))) {
            Accounts::safely(fn () => $u->notify(new Connected('telegram', $p['phone_hint'] ?? null)));
        }
    }

    private function user(string $id): ?User
    {
        return User::find($id);
    }

    private function trade(array $p, ?string $trace): void
    {
        $u = $this->user($p['user_id']);
        if (! $u) {
            return;
        }
        $ch = Channel::find($p['channel_id'] ?? '')?->title ?? 'your channel';
        $sym = $p['symbol'];
        $side = strtoupper((string) ($p['side'] ?? ''));
        $practice = ($p['mode'] ?? '') === 'paper' ? ' (practice)' : '';
        if ($p['status'] === 'failed') {
            $u->notify(new TradeAlert('trade_failed', "Couldn't copy {$sym}", trim(($p['error'] ?? 'The broker refused the order').' · '.$ch), $p));

            return;
        }
        if ($p['action'] === 'open' && ! empty($p['error'])) {
            // opened, but MetaTrader refused its stop loss / take profit: the trade is unprotected
            $u->notify(new TradeAlert('stops_missing', ($side === 'SELL' ? 'Sold ' : 'Bought ').self::n($p['volume']).' '.$sym.' with NO stop loss'.$practice,
                '@ '.self::n($p['price']).' · '.$p['error'].'. Set the SL in MetaTrader or close the trade. · '.$ch, $p + ['trace_id' => $trace]));

            return;
        }
        if (($p['order_type'] ?? 'market') !== 'market' && in_array($p['action'], ['open', 'close'], true) && ($p['action'] === 'open' || empty($p['price']))) {
            // an order that waits for its price is not a trade yet, and taking it back closes nothing
            $order = strtolower($side).' '.self::n($p['volume']).' '.$sym;
            $u->notify($p['action'] === 'open'
                ? new TradeAlert('trade_opened', "Order placed: {$order}{$practice}", 'Waiting for '.self::n($p['price']).($p['sl'] ? ' · SL '.self::n($p['sl']) : '').' · '.$ch, $p + ['trace_id' => $trace])
                : new TradeAlert('trade_closed', "Order cancelled: {$order}{$practice}", 'Price didn\'t come back to the entry, so no trade was opened. · '.$ch, $p + ['trace_id' => $trace]));

            return;
        }
        [$kind, $title] = match ($p['action']) {
            'open' => ['trade_opened', ($side === 'SELL' ? 'Sold ' : 'Bought ').self::n($p['volume']).' '.$sym.$practice],
            'modify' => ['trade_modified', "Updated {$sym} #{$p['ticket']}{$practice}"],
            'close' => ['trade_closed', 'Closed '.self::n($p['closed_volume'] ?? $p['volume']).' '.$sym.$practice],
        };
        $body = match ($p['action']) {
            'open' => '@ '.self::n($p['price']).($p['sl'] ? ' · SL '.self::n($p['sl']) : '').($p['tp'] ? ' · TP '.self::n($p['tp']) : '').' · '.$ch,
            'modify' => trim(($p['sl'] ? 'SL '.self::n($p['sl']).' ' : '').($p['tp'] ? 'TP '.self::n($p['tp']) : '')).' · '.$ch,
            'close' => ($p['profit'] !== null ? 'Result '.self::n($p['profit']).' · ' : '').$ch,
        };
        $u->notify(new TradeAlert($kind, $title, $body, $p + ['trace_id' => $trace]));
    }

    private function closed(array $p): void
    {
        if ($u = $this->user($p['user_id'])) {
            $money = isset($p['profit']) ? sprintf(' %s%.2f', $p['profit'] >= 0 ? '+' : '−', abs($p['profit'])) : '';
            $at = isset($p['close_price']) ? ' at '.rtrim(rtrim(number_format((float) $p['close_price'], 5, '.', ''), '0'), '.') : '';
            $body = match ($p['reason']) {
                'tp' => "Take profit hit{$at}.{$money}",
                'sl' => "Stop loss hit{$at}.{$money}",
                'broker' => 'Closed at your broker (stop-loss, take-profit or by hand).'.$money,
                default => 'Closed by the channel.',
            };
            $u->notify(new TradeAlert('position_closed', "{$p['symbol']} #{$p['ticket']} closed", $body, $p));
        }
    }

    private function limit(array $p): void
    {
        if ($u = $this->user($p['user_id'])) {
            if ($p['limit'] === 'awaiting_confirm') {
                $this->askFirst($u, $p);

                return;
            }
            if (in_array($p['limit'], ['confirm_rejected', 'levels_to_follow', 'post_deleted', 'already_banked', 'sl_kept', 'tps_off'], true)) {
                return; // tapped Skip: they know / half was banked already, the rest runs on / "BUY NOW" with Enter on NOW off: the SL/TP post opens it
            }
            if ($p['limit'] === 'levels_missing') {
                $u->notify(new TradeAlert('levels_missing', 'No SL/TP from the channel',
                    'The channel said '.($p['detail'] ?? 'buy or sell now').'. They stay protected by that stop loss; check them, or close them in the app or with Close all in the bot.', $p));

                return;
            }
            if ($p['limit'] === 'no_stop_closed') {
                $u->notify(new TradeAlert('levels_missing', 'Closed: no stop loss came',
                    ($p['detail'] ?? 'No usable stop loss came from the channel').', so the trade was closed to protect your account.', $p));

                return;
            }
            if (in_array($p['limit'], ['duplicate_signal', 'duplicate_edit'], true)) {
                $u->notify(new TradeAlert('signal_duplicate', 'Repeat signal not copied', $p['limit'] === 'duplicate_edit'
                    ? 'The channel edited a post you already copied. Only SL/TP changes are applied; it is never opened twice.'
                    : 'The channel posted the same signal again ('.($p['detail'] ?? 'already copied').'), so it was not opened twice.', $p));

                return;
            }
            $why = match ($p['limit']) {
                'kill_switch' => 'copying is paused',
                'no_subscription' => 'your plan has ended',
                'orders_month_limit' => 'your plan\'s orders for this month are used up ('.($p['detail'] ?? 'limit reached').'); copying starts again on the 1st',
                'no_account_snapshot' => 'your MetaTrader was not connected to PipStream (open it, with AutoTrading on)',
                'max_open_trades' => 'you reached your open-trade limit',
                'max_daily_loss' => 'today\'s loss limit was reached',
                'sizing' => 'the post gave no price to size the trade from',
                'no_price' => 'there was no live price yet to place the safety stop loss',
                'stale_signal' => 'it reached PipStream too late to trade safely ('.($p['detail'] ?? 'old post').')',
                'price_beyond_sl' => 'price had already gone through the signal\'s stop loss',
                'price_beyond_tp1' => 'price had already reached the first take profit',
                'entry_slippage_exceeded' => 'price had moved too far from the signal\'s entry',
                'sl_not_movable' => 'price had not passed the entry yet, so the stop loss was not moved',
                'below_min_lot' => ! empty($p['detail']) && str_contains($p['detail'], 'half') ? $p['detail'] : 'the trade size came out below your broker\'s minimum lot',
                'none_in_profit' => 'no trade was in profit at that moment, so none was closed',
                'sl_too_far' => 'the new stop loss was so far away that it looks like a typing mistake, so yours stays where it is',
                'tp_too_far' => 'the new take profit was not a price near this trade, so yours stays where it is',
                'strategy_size' => 'your trade size can\'t be split in two at this broker. Choose a bigger size for this channel',
                'strategy_connector' => '"Bank half, protect the rest" works on Practice and on MetaTrader with the PipStream EA',
                'nothing_pending' => 'the order had already filled, so the running trade was left open',
                'confirm_expired' => 'you didn\'t tap Copy it within 5 minutes',
                default => str_replace('_', ' ', $p['limit']),
            };
            $title = match (true) {
                $p['limit'] === 'nothing_pending' => 'Nothing to cancel',
                $p['limit'] === 'sl_too_far' => 'Stop loss not changed',
                $p['limit'] === 'tp_too_far' => 'Take profit not changed',
                $p['limit'] === 'none_in_profit' => 'Nothing closed',
                $p['limit'] === 'below_min_lot' && str_contains((string) ($p['detail'] ?? ''), 'half') => 'Profit-taking not applied',
                default => 'Signal skipped',
            };
            $u->notify(new TradeAlert('signal_skipped', $title, ($title === 'Signal skipped' ? 'Not copied because ' : 'Nothing changed: ').$why.'.', $p));
        }
    }

    /**
     * "Ask me before each trade": the risk engine holds the signal (pending id in detail) and
     * the customer gets Copy it / Skip buttons in the bot. Without a bot chat it can't ask, so the
     * app says why the signal waits.
     */
    private function askFirst(User $u, array $p): void
    {
        $pid = (string) $p['detail'];
        if (! Cache::add("botasked:{$pid}", 1, now()->addMinutes(10))) {
            return; // event replayed
        }
        $sig = DB::table('signals')->where('id', $p['signal_id'])->first();
        $payload = $sig ? (json_decode($sig->payload, true) ?: []) : [];
        $line = \App\Pipstream\Bot\BotScreens::signalLine($payload + ['symbol' => $sig->symbol ?? null, 'side' => $sig->side ?? null]);
        $ch = Channel::find($sig->channel_id ?? '')?->title ?? 'your channel';
        $acct = DB::table('broker_accounts')->where('id', $p['broker_account_id'])->first();
        Cache::put("botpending:{$pid}", $u->id, now()->addMinutes(6));
        Cache::put("botpendingtext:{$pid}", trim(strtoupper((string) ($payload['side'] ?? '')).' '.($payload['symbol'] ?? '')), now()->addMinutes(6));
        $sent = false;
        \App\Pipstream\Bot\Bot::quietly(function () use ($u, $ch, $line, $acct, $pid, &$sent) {
            $sent = \App\Pipstream\Bot\Bot::toUser($u, "🙋 New signal from {$ch}\n{$line}\n\nCopy it to ".($acct->label ?? 'your account')
                .(($acct->connector ?? '') === 'paper' ? ' (practice)' : '').'? Tap within 5 minutes.',
                [['✅ Copy it' => "cf:y:{$pid}", '✖ Skip' => "cf:n:{$pid}"]]);
        });
        if (! $sent) {
            $u->notify(new TradeAlert('signal_skipped', 'Signal waiting for your OK',
                "{$ch} posted {$line}. You asked to confirm each trade, which happens in the PipStream Telegram bot. Connect it in Settings → Telegram alerts, or turn off \"Ask me first\" for this channel.", $p));
        }
    }

    private static function n($v): string
    {
        return $v === null ? '' : rtrim(rtrim(number_format((float) $v, 5, '.', ''), '0'), '.');
    }
}
