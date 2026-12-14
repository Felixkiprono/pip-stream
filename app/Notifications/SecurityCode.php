<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A one-time sign-in or settings code. Email only (never the Telegram bot: a second factor should
 * not land in the same place as the "It wasn't me" button an attacker could also see).
 * The code is in the message body only; it is never logged or stored in clear.
 */
class SecurityCode extends Notification
{
    use Queueable;

    /** @param 'login'|'enable'|'disable' $purpose */
    public function __construct(#[\SensitiveParameter] public string $code, public string $purpose, public int $minutes) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $why] = match ($this->purpose) {
            'enable' => ['Your code to turn on two-step sign-in', 'You asked to turn on two-step sign-in for PipStream.'],
            'disable' => ['Your code to turn off two-step sign-in', 'You asked to turn off two-step sign-in for PipStream.'],
            default => ['Your PipStream sign-in code', 'Someone, hopefully you, entered your password to sign in to PipStream.'],
        };

        return (new MailMessage)
            ->subject($subject)
            ->line($why)
            ->line("Your code is: **{$this->code}**")
            ->line("It works once and expires in {$this->minutes} minutes. PipStream will never ask you for this code by phone, Telegram or chat.")
            ->line('If you did not ask for it, someone may know your password. Change it from Settings or with "Forgot password".')
            ->salutation('The PipStream team');
    }
}
