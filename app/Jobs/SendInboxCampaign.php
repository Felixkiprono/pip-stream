<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\InboxMessage;
use App\Pipstream\Inbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Puts one Admin → Inbox message in each recipient's Inbox (and their bot chat when asked). */
class SendInboxCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $campaignId) {}

    public function handle(): void
    {
        $c = DB::table('inbox_campaigns')->where('id', $this->campaignId)->first();
        if (! $c || $c->finished_at) {
            return;
        }
        $done = 0;
        Inbox::audience($c->audience, $c->user_id)->orderBy('id')->chunkById(200, function ($users) use ($c, &$done) {
            foreach ($users as $u) {
                /** @var User $u */
                try {
                    $u->notify(new InboxMessage($c->title, $c->body, $c->link_url, $c->link_label, (bool) $c->telegram, (int) $c->id));
                    $done++;
                } catch (Throwable $e) {
                    report($e); // one blocked bot chat must not stop the rest
                }
                if ($c->telegram) {
                    usleep(50_000); // stay well under Telegram's 30 messages a second
                }
            }
            DB::table('inbox_campaigns')->where('id', $c->id)->update(['delivered' => $done]);
        });
        DB::table('inbox_campaigns')->where('id', $c->id)->update(['delivered' => $done, 'finished_at' => now()]);
    }
}
