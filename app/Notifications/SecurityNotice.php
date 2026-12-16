<?php

namespace App\Notifications;

use App\Pipstream\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Security events the owner should hear about: two-step sign-in turned on or off, a sign-in from
 * a device or country we have not seen on this account before, other devices signed out.
 * Worded neutrally: an unfamiliar location is often a VPN or a mobile network, not an attack.
 */
class SecurityNotice extends Notification
{
    use Queueable;

    /** @param 'two_factor_on'|'two_factor_off'|'two_factor_reset'|'new_sign_in'|'sessions_revoked'|'google_linked'|'google_unlinked'|'authenticator_on'|'authenticator_reset'|'recovery_codes'|'email_changed'|'staff_role' $kind */
    public function __construct(public string $kind, public array $context = [], public ?string $at = null)
    {
        $this->at ??= now()->utc()->format('j M Y, H:i').' UTC';
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->context;
        $where = trim(implode(', ', array_filter([$c['browser'] ?? null, $c['os'] ?? null])).
            (! empty($c['place']) ? ' · near '.$c['place'].' (approximate, from the IP address)' : '').
            (! empty($c['ip']) ? ' · IP '.$c['ip'] : ''), ' ·');
        $m = (new MailMessage)->salutation('The PipStream team');

        return match ($this->kind) {
            'authenticator_on' => $m->subject('Authenticator app set up for PipStream admin')
                ->line("An authenticator app was set up for your PipStream staff account on {$this->at}. Signing in now needs your password and a code from that app.")
                ->line('Keep your recovery codes somewhere safe: each one signs you in once if you lose your phone.')
                ->line("If this wasn't you, contact the PipStream superadmin straight away."),
            'authenticator_reset' => $m->subject('Your PipStream authenticator was removed')
                ->line("The authenticator app on your PipStream staff account was removed on {$this->at}".(! empty($c['by']) ? ' by '.$c['by'] : '').', and every device was signed out.')
                ->line('Next time you open the admin console you will be asked to set up an authenticator again.')
                ->line("If you didn't expect this, contact the PipStream superadmin."),
            'recovery_codes' => $m->subject('New PipStream recovery codes')
                ->line("New recovery codes were made for your PipStream staff account on {$this->at}. The old ones no longer work.")
                ->line("If this wasn't you, contact the PipStream superadmin."),
            'email_changed' => $m->subject('Your PipStream sign-in email was changed')
                ->line("On {$this->at}, the sign-in email of your PipStream account was changed to ".($c['email'] ?? 'a new address').'.')
                ->line("If this wasn't you, contact the PipStream superadmin straight away."),
            'staff_role' => $m->subject(($c['role'] ?? '') === 'customer' ? 'Your PipStream staff access was removed' : 'Your PipStream staff role changed')
                ->line(($c['role'] ?? '') === 'customer'
                    ? "Your access to the PipStream admin console was removed on {$this->at}."
                    : "Your PipStream staff role is now {$c['role']} (changed on {$this->at})."),
            'two_factor_on' => $m->subject('Two-step sign-in is on')
                ->line("Two-step sign-in was turned on for your PipStream account on {$this->at}. From now on, signing in needs your password and a code we email to you.")
                ->line("If this wasn't you, reset your password and contact support."),
            'two_factor_off' => $m->subject('Two-step sign-in was turned off')
                ->line("Two-step sign-in was turned off for your PipStream account on {$this->at}.")
                ->line("If this wasn't you, reset your password right away, turn it back on in Settings → Security, and contact support.")
                ->action('Reset my password', PublicUrl::to('/forgot-password')),
            'two_factor_reset' => $m->subject('Two-step sign-in was reset by PipStream support')
                ->line("PipStream support turned off two-step sign-in on your account on {$this->at}, at your request.")
                ->line("If you didn't ask for this, reply to this email straight away."),
            'sessions_revoked' => $m->subject('Your other devices were signed out')
                ->line("Every other device signed in to your PipStream account was signed out on {$this->at}.")
                ->line("If this wasn't you, reset your password."),
            'google_linked' => $m->subject('Google sign-in was added to your account')
                ->line("On {$this->at}, the Google account ".($c['google_email'] ?? '')." was connected to your PipStream account. It can now be used to sign in.")
                ->line("If this wasn't you, open Settings → Security to remove it, then reset your password.")
                ->action('Review security', PublicUrl::to('/app/security')),
            'google_unlinked' => $m->subject('Google sign-in was removed from your account')
                ->line("On {$this->at}, the Google account ".($c['google_email'] ?? '')." was disconnected from your PipStream account. It can no longer be used to sign in.")
                ->line("If this wasn't you, reset your password and contact support."),
            default => $m->subject('New sign-in to PipStream')
                ->line("Your PipStream account was signed in to on {$this->at} from a device or place we haven't seen on your account recently:")
                ->line($where ?: 'Unknown device')
                ->line('If this was you, there is nothing to do. Locations from an IP address are approximate and VPNs or mobile networks can show a different city or country.')
                ->line("If it wasn't you, open Settings → Security to sign that device out, then change your password.")
                ->action('Review sign-ins', PublicUrl::to('/app/security')),
        };
    }
}
