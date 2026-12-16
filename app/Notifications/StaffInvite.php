<?php

namespace App\Notifications;

use App\Pipstream\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Admin → Team: "You were added to PipStream as <role>", with a link to choose a password. */
class StaffInvite extends Notification
{
    use Queueable;

    public function __construct(#[\SensitiveParameter] public ?string $token, public string $role, public string $by, public bool $hasPassword = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $what = ['viewer' => 'a viewer (read-only)', 'support' => 'support', 'admin' => 'an admin'][$this->role] ?? $this->role;
        $m = (new MailMessage)->subject('You were added to the PipStream admin team')
            ->line("{$this->by} added you to the PipStream admin console as {$what}.");
        if ($this->token) {
            $minutes = config('auth.passwords.users.expire', 60);
            $m->line('Choose a password to get started. After that you will set up an authenticator app (Google Authenticator, 1Password, Authy or similar): the admin console always needs a code from it.')
                ->action('Choose my password', PublicUrl::to('/reset-password', ['token' => $this->token, 'email' => $notifiable->email, 'invite' => 1]))
                ->line("This link works for {$minutes} minutes. If it has expired, use \"Forgot password\" on the sign-in page.");
        } else {
            $m->line('Sign in with your usual PipStream password. You will be asked to set up an authenticator app before the admin console opens.')
                ->action('Open the admin console', \App\Pipstream\AdminPath::url('login'));
        }

        return $m->salutation('The PipStream team');
    }
}
