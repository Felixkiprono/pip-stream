<?php

namespace App\Pipstream;

use App\Http\Controllers\BrokerController;
use App\Models\BrokerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Where a customer's signals go right now (practice or their MetaTrader) and how each account is
 * doing. Drives the Practice / Live switch and the live numbers on Home.
 */
class Trading
{
    /** MetaTrader first, then the practice account, then anything else already connected. */
    public const ORDER = ['ea_bridge' => 0, 'metaapi' => 0, 'mt5_bridge' => 0, 'paper' => 1];

    public static function sort($accounts)
    {
        return $accounts->sortBy(fn ($b) => [self::ORDER[$b->connector] ?? 2, (string) $b->created_at])->values();
    }

    /** @return array{mode: string, watch_only: int, accounts: array} mode: practice | live | mixed | none */
    public static function overview(User $u): array
    {
        $rules = DB::table('copy_rules')->join('subscriptions', fn ($j) => $j->on('subscriptions.channel_id', '=', 'copy_rules.channel_id')
            ->on('subscriptions.user_id', '=', 'copy_rules.user_id'))
            ->where('copy_rules.user_id', $u->id)->where('copy_rules.enabled', true)
            ->get(['copy_rules.broker_account_id', 'copy_rules.mode']);
        $copying = $rules->where('mode', '!=', 'shadow')->countBy('broker_account_id');
        $positions = DB::table('positions')->where('user_id', $u->id)->groupBy('broker_account_id')
            ->selectRaw("broker_account_id, count(*) filter (where status = 'open') as open,
                coalesce(sum(profit) filter (where status = 'closed' and closed_at >= ?), 0) as today", [now()->startOfDay()])
            ->get()->keyBy('broker_account_id');

        $accounts = self::sort($u->brokerAccounts()->where('enabled', true)->get())
            ->map(fn (BrokerAccount $b) => self::account($b) + [
                'channels' => (int) ($copying[$b->id] ?? 0),
                'open_trades' => (int) ($positions[$b->id]->open ?? 0),
                'closed_today' => round((float) ($positions[$b->id]->today ?? 0), 2),
            ])->all();
        $used = collect($accounts)->where('channels', '>', 0);

        return [
            'mode' => match (true) {
                $used->isEmpty() => 'none',
                $used->count() > 1 => 'mixed',
                default => $used->first()['kind'] === 'practice' ? 'practice' : 'live',
            },
            'watch_only' => $rules->where('mode', 'shadow')->count(),
            'accounts' => $accounts,
        ];
    }

    /** One account with the latest numbers its terminal (or the practice engine) reported. */
    private static function account(BrokerAccount $b): array
    {
        $p = app(BrokerController::class)->present($b);
        if ($b->connector === 'ea_bridge') {
            $state = LiveGate::state($b);
            $info = $state;
            $open = isset($state['positions']) ? collect($state['positions'])->sum(fn ($x) => (float) ($x['profit'] ?? 0)) : null;
        } else {
            $raw = rescue(fn () => app(Bus::class)->redis()->client()->get(config('pipstream.stream_prefix', 'ps').":acct:{$b->id}:info"), null, false);
            $info = is_string($raw) ? json_decode($raw, true) : null;
            // practice trades are only valued when they close
            $open = $b->connector !== 'paper' && isset($info['equity'], $info['balance']) ? $info['equity'] - $info['balance'] : null;
        }

        return [
            'id' => $b->id, 'label' => $b->label, 'connected' => $p['connected'],
            'metatrader' => in_array($b->connector, ['ea_bridge', 'metaapi', 'mt5_bridge'], true),
            'kind' => $b->connector === 'paper' ? 'practice' : ($p['money']['kind'] ?? 'unknown'),
            'detail' => $p['connected'] ? null : ($p['status']['detail'] ?? null),
            'login' => isset($info['login']) ? (string) $info['login'] : $p['login_hint'], 'company' => $info['company'] ?? null,
            'balance' => isset($info['balance']) ? (float) $info['balance'] : null,
            'currency' => $info['currency'] ?? null,
            'open_profit' => $open !== null ? round($open, 2) : null,
        ];
    }
}
