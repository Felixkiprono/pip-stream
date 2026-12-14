<?php

namespace App\Notifications;

use App\Pipstream\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A reply to feedback a customer sent ("we fixed the problem you reported"). Sent only when staff choose to. */
class FeedbackUpdate extends Notification
{
    use Queueable;

    public function __construct(public string $ref, public string $status, public string $reply, public string $excerpt) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $state = match ($this->status) {
            'resolved' => 'is resolved',
            'closed' => 'is closed',
            'in_progress' => 'is being worked on',
            default => 'has an update',
        };

        return (new MailMessage)
            ->subject("Your PipStream feedback {$this->ref} {$state}")
            ->line("You wrote: \"{$this->excerpt}\"")
            ->line($this->reply)
            ->line('Thank you for telling us. Reply to this email if something still isn\'t right.')
            ->action('See your feedback', PublicUrl::to('/app/settings'))
            ->salutation('The PipStream team');
    }
}
