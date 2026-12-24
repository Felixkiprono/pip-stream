<?php

namespace App\Pipstream;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * When customers use the app: one member_visits row per visit. EnsureActive calls touch() at most
 * every 5 minutes per person, so visit lengths are right to about 5 minutes. Only times are kept,
 * never which pages were opened. Pruned with the sign-in history (pipstream:prune-security).
 */
class Visits
{
    /** Away for longer than this starts a new visit. */
    public const GAP_MINUTES = 30;

    public static function touch(User $u): void
    {
        if ($u->isStaff()) {
            return;
        }
        $open = DB::table('member_visits')->where('user_id', $u->id)->where('last_at', '>=', now()->subMinutes(self::GAP_MINUTES))
            ->orderByDesc('last_at')->value('id');
        $open
            ? DB::table('member_visits')->where('id', $open)->update(['last_at' => now()])
            : DB::table('member_visits')->insert(['user_id' => $u->id, 'started_at' => now(), 'last_at' => now()]);
    }
}
