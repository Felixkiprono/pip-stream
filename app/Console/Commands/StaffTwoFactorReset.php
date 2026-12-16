<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Pipstream\Security\StaffTwoFactor;
use Illuminate\Console\Command;

/**
 * Locked out of the admin console (lost phone, no recovery codes)? On the server:
 *
 *   php artisan pipstream:staff-2fa-reset felixkiprono@yahoo.com
 *
 * Removes that staff member's authenticator and signs them out everywhere. Their next sign-in
 * (password only) opens the "set up your authenticator" step before the admin console.
 * Forgot the password too? Superadmin: `php artisan pipstream:superadmin --seed` resets it to
 * PS_SUPERADMIN_PASSWORD. Others: "Forgot password" on the sign-in page.
 */
class StaffTwoFactorReset extends Command
{
    protected $signature = 'pipstream:staff-2fa-reset {email} {--reason=locked out, reset from the server}';

    protected $description = 'Remove a staff member\'s authenticator app (2FA) so they can set it up again';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $u = User::where('email', $email)->first();
        if (! $u) {
            $this->error("No account with the email {$email}.");

            return self::FAILURE;
        }
        if (! $u->isStaff()) {
            $this->error("{$email} is a customer, not staff. Customers' email codes are reset from Admin → Customers.");

            return self::FAILURE;
        }
        $had = StaffTwoFactor::enabled($u);
        StaffTwoFactor::reset($u, 'artisan', (string) $this->option('reason'));
        $this->info($had
            ? "Authenticator removed for {$email} ({$u->role}) and every device signed out."
            : "{$email} ({$u->role}) had no authenticator set up. Every device was signed out.");
        $this->line('Next: sign in with the password, then scan the new QR code on the "Set up your authenticator" screen.');

        return self::SUCCESS;
    }
}
