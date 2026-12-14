<?php

namespace App\Console\Commands;

use App\Pipstream\AuditChain;
use Illuminate\Console\Command;

/** Checks the audit log's hash chain. Exit code 1 if any row was changed or removed out of order. */
class AuditVerify extends Command
{
    protected $signature = 'pipstream:audit-verify';

    protected $description = 'Verify the audit log hash chain (tamper evidence)';

    public function handle(): int
    {
        $r = AuditChain::verify();
        if ($r['ok']) {
            $this->info("audit log OK: {$r['rows']} rows, seq {$r['first_seq']}..{$r['last_seq']}");

            return self::SUCCESS;
        }
        $this->error("audit log BROKEN at seq {$r['broken_at']}: {$r['problem']} ({$r['rows']} rows verified before it)");

        return self::FAILURE;
    }
}
