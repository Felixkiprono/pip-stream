<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Confirm your email" after sign-up, or "confirm your new email" after a change. */
class VerifyEmail extends Notification
{
    use Queueable;

    /** @param 'verify'|'change' $purpose */
    public function __construct(#[\SensitiveParameter] public string $url, public string $purpose, public int $hours) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = (new MailMessage)->salutation('The PipStream team');

        return $this->purpose === 'change'
            ? $m->subject('Confirm your new PipStream email')
                ->line('You asked to change the sign-in email of your PipStream account to this address.')
                ->action('Confirm new email', $this->url)
                ->line("The link works once and expires in {$this->hours} hours. Until you open it, nothing changes.")
                ->line("If you didn't ask for this, ignore this email.")
            : $m->subject('Confirm your PipStream email')
                ->line('Confirm this is your email so trade alerts and security notices reach you.')
                ->action('Confirm email', $this->url)
                ->line("The link works once and expires in {$this->hours} hours.")
                ->line("If you didn't sign up for PipStream, ignore this email.");
    }
}
