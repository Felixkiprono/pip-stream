<?php

namespace App\Console\Commands;

use App\Pipstream\Billing\BillingService;
use Illuminate\Console\Command;

/** Applies provider webhooks held while billing was off, and retries failed ones; then expires lapsed paid plans. */
class BillingRetry extends Command
{
    protected $signature = 'pipstream:billing-retry';

    protected $description = 'Apply held or failed billing webhooks and expire lapsed paid plans (only while BILLING_ENABLED=true)';

    public function handle(BillingService $billing): int
    {
        if (! $billing->enabled()) {
            $this->info('Billing is off (BILLING_ENABLED=false): nothing to do.');

            return self::SUCCESS;
        }
        $done = $billing->retry();
        $expired = $billing->sweep();
        $this->info(count($done).' event(s) processed, '.$expired.' plan(s) expired.');

        return self::SUCCESS;
    }
}
