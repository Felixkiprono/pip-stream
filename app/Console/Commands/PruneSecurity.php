<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Pipstream\Security\LoginSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention, run daily by the scheduler:
 * - two-step codes: deleted a day after they were issued
 * - sign-in history, ended sessions and app visits: PS_LOGIN_HISTORY_DAYS (default 180)
 * - idle sessions past SESSION_LIFETIME: marked expired
 * - admin audit log: PS_AUDIT_RETENTION_DAYS (default 730), oldest rows first, so the hash
 *   chain still verifies from the first remaining row. 0 keeps audit rows forever (legal hold).
 * - customer exports are streamed and never stored, so there is nothing to expire.
 */
class PruneSecurity extends Command
{
    protected $signature = 'pipstream:prune-security';

    protected $description = 'Delete security records past their retention period';

    public function handle(): int
    {
        $codes = DB::table('two_factor_codes')->where('created_at', '<', now()->subDay())->delete();
        $expired = LoginSessions::expireIdle();
        $days = (int) config('pipstream.login_history_days');
        $attempts = DB::table('login_attempts')->where('created_at', '<', now()->subDays($days))->delete();
        $sessions = DB::table('login_sessions')->whereNotNull('ended_at')->where('ended_at', '<', now()->subDays($days))->delete();
        $visits = DB::table('member_visits')->where('last_at', '<', now()->subDays($days))->delete();
        $audit = 0;
        if (($keep = (int) config('pipstream.audit_retention_days')) > 0) {
            $audit = DB::transaction(function () use ($keep) {
                DB::statement("set local pipstream.audit_prune = 'on'");

                return DB::table('audit_log')->where('at', '<', now()->subDays($keep))->delete();
            });
            if ($audit) {
                AuditLog::record('laravel', 'audit_pruned', 'audit_log', null, ['rows' => $audit, 'older_than_days' => $keep]);
            }
        }
        $this->info("codes {$codes}, sessions expired {$expired}, sign-ins {$attempts}, ended sessions {$sessions}, visits {$visits}, audit rows {$audit}");

        return self::SUCCESS;
    }
}
