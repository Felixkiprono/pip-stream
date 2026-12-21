<?php

namespace App\Http\Controllers;

use App\Pipstream\KillSwitch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Public status page (/status): whether the parts customers rely on are working, from the
 * watchdog's platform incidents (system_alerts without a user). Never shows a customer's own
 * alerts (MetaTrader or Telegram offline), alert details or internal names.
 */
class StatusController extends Controller
{
    /** What customers see => the watchdog keys behind it. */
    public const COMPONENTS = [
        'signals' => ['Reading signals from Telegram', ['engine:intake']],
        'trades' => ['Placing trades', ['engine:risk', 'engine:executor', 'errors:orders']],
        'alerts' => ['Alerts and emails', ['worker:queue', 'worker:events']],
        'app' => ['Website and app', ['errors:app', 'errors:jobs']],
    ];

    public const HISTORY_DAYS = 14;

    public function show(KillSwitch $kill)
    {
        return Cache::remember('public-status', 30, function () use ($kill) {
            $open = DB::table('system_alerts')->whereNull('user_id')->whereNull('resolved_at')->get(['key', 'severity']);
            try {
                $paused = $kill->isOn(null);
            } catch (Throwable) {
                $paused = false;
            }
            $components = [];
            foreach (self::COMPONENTS as $id => [$name, $keys]) {
                $hits = $open->whereIn('key', $keys);
                $state = $hits->where('severity', 'error')->isNotEmpty() ? 'down' : ($hits->isNotEmpty() ? 'degraded' : 'ok');
                if ($id === 'trades' && $paused && $state === 'ok') {
                    $state = 'paused';
                }
                $components[] = ['id' => $id, 'name' => $name, 'state' => $state];
            }
            $component = function (string $key): ?string {
                foreach (self::COMPONENTS as $id => [, $keys]) {
                    if (in_array($key, $keys, true)) {
                        return $id;
                    }
                }

                return null;
            };
            $incidents = DB::table('system_alerts')->whereNull('user_id')->where('started_at', '>=', now()->subDays(self::HISTORY_DAYS))
                ->orderByDesc('started_at')->limit(30)->get(['key', 'severity', 'started_at', 'resolved_at'])
                ->map(fn ($a) => ['component' => $component($a->key), 'severity' => $a->severity === 'error' ? 'outage' : 'slow',
                    'started_at' => $a->started_at, 'resolved_at' => $a->resolved_at])
                ->filter(fn ($a) => $a['component'] !== null)->values();
            $states = array_column($components, 'state');

            return [
                'overall' => in_array('down', $states, true) ? 'down' : (array_diff($states, ['ok']) ? 'degraded' : 'ok'),
                'components' => $components,
                'incidents' => $incidents,
                'history_days' => self::HISTORY_DAYS,
                'checked_at' => now()->toIso8601String(),
            ];
        });
    }
}
