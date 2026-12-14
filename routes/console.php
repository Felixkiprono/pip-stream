<?php

use App\Jobs\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reliability (compose service "scheduler" runs schedule:work): a heartbeat job proves the queue
// worker runs, and the watchdog alerts the operators when anything stops.
Schedule::job(new QueueHeartbeat)->everyMinute()->name('queue-heartbeat');
Schedule::command('pipstream:watchdog')->everyMinute()->withoutOverlapping(5);
// The PipStream bot: evening summary in each linked chat, plan reminders
Schedule::command('pipstream:bot-daily')->dailyAt((string) config('pipstream.bot_daily_at'))->withoutOverlapping(30);
// Retention: sign-in history, expired codes and sessions, old audit rows (see PruneSecurity)
Schedule::command('pipstream:prune-security')->dailyAt('02:30')->withoutOverlapping(30);
// Billing (does nothing while BILLING_ENABLED=false): retry held or failed webhooks, expire lapsed paid plans
Schedule::command('pipstream:billing-retry')->everyFifteenMinutes()->withoutOverlapping(10);
