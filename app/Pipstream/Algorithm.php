<?php

namespace App\Pipstream;

use App\Models\CopyRule;
use App\Models\User;

/**
 * Who may run the trading algorithm ("Bank half, protect the rest"). It is locked to the owner's
 * accounts while it is being tested: the superadmin, and users.algo_access. The engine checks the
 * same two things for every signal (risk_engine/strategy.py, allowed_only).
 */
class Algorithm
{
    public static function allowed(User $u): bool
    {
        return $u->isSuperadmin() || (bool) $u->algo_access;
    }

    /**
     * Back to plain copying on every channel. Returns the ids of the changed rules. Open trades are not
     * touched: strategy_ended keeps the algorithm's time limit on the ones it opened itself.
     *
     * @return list<string>
     */
    public static function stop(string $userId): array
    {
        $rules = CopyRule::where('user_id', $userId)->whereRaw("limits->>'strategy' is not null")->get();
        foreach ($rules as $rule) {
            $limits = (array) $rule->limits;
            unset($limits['strategy']);
            $rule->update(['limits' => $limits + ['strategy_ended' => now()->timestamp]]);
        }

        return $rules->pluck('id')->all();
    }
}
