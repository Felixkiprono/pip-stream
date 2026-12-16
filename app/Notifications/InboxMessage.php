<?php

namespace App\Notifications;

use App\Notifications\Channels\TelegramBotChannel;
use App\Pipstream\PublicUrl;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * A message in the customer's Inbox that is not about one trade: something the team wrote in
 * Admin → Inbox (kind "message") or a notice the system sends, like the welcome guide (kind
 * "notice"). Stored with the alerts, so it shares the unread badge. Copied to the Telegram bot
 * only when asked and only to customers who connected the bot.
 */
class InboxMessage extends Notification
{
    public const KINDS = ['message', 'notice'];

    public function __construct(public string $title, public string $body, public ?string $linkUrl = null,
        public ?string $linkLabel = null, public bool $telegram = false, public ?int $campaignId = null, public string $kind = 'message') {}

    public function via(object $notifiable): array
    {
        $via = ['database'];
        if ($this->telegram && DB::table('notification_prefs')->where(['user_id' => $notifiable->id, 'channel' => 'telegram_bot'])->whereNotNull('address')->exists()) {
            $via[] = TelegramBotChannel::class;
        }

        return $via;
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'body' => $this->body,
            'link_url' => $this->linkUrl, 'link_label' => $this->linkLabel, 'campaign_id' => $this->campaignId,
            'from' => $this->kind === 'message' ? 'PipStream team' : 'PipStream'];
    }

    public function toTelegram(object $notifiable): string
    {
        return "📬 {$this->title}\n\n{$this->body}";
    }

    public function telegramButtons(object $notifiable): array
    {
        $url = $this->linkUrl ? (str_starts_with($this->linkUrl, '/') ? PublicUrl::to($this->linkUrl) : $this->linkUrl) : PublicUrl::to('/app/alerts');

        return [[($this->linkUrl ? ($this->linkLabel ?: 'Open') : '📬 Open my inbox') => $url]];
    }

    public function telegramIsTradeAlert(): bool
    {
        return false;
    }
}
