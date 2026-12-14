<?php

namespace App\Notifications;

use App\Pipstream\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent once after sign-up, straight from the web process (Accounts::mailNow), not the queue.
 *  Founding members are told what they got. Transactional. */
class Welcome extends Notification
{
    use Queueable;

    public function __construct(public ?int $founding = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $first = trim(strtok((string) $notifiable->name, ' ') ?: '');
        $m = (new MailMessage)
            ->subject($this->founding ? 'Welcome, Founding Member' : 'Welcome to PipStream')
            ->greeting($first ? "Welcome, {$first}!" : 'Welcome!')
            ->line('PipStream copies the signals from the Telegram channels you follow straight to your broker.');
        if ($this->founding) {
            $m->line('You are one of our first '.config('pipstream.founding_slots').' **Founding Members**. Your PipStream membership is free for as long as PipStream runs the service, with every Pro feature (live copying and more broker accounts). You will never be asked to pay for it. Your founding number appears in the app once the founding group is complete.')
                ->line('Founding membership is a thank-you, not a trade: it never depends on reviews or feedback. The full offer terms: '.\App\Pipstream\PublicUrl::to('/founding-terms'));
        } else {
            $m->line('You start with a free trial and a practice account, so you can watch it copy trades before any real money is involved.');
        }

        return $m->line('Next: link your Telegram, pick the channels to copy and choose a copy style. It takes about two minutes.')
            ->action('Finish setting up', PublicUrl::to('/start/telegram'))
            ->salutation('Happy trading, the PipStream team');
    }
}
