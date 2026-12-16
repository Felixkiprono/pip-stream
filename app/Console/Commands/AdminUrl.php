<?php

namespace App\Console\Commands;

use App\Pipstream\AdminPath;
use Illuminate\Console\Command;

/** Where is the admin console?   php artisan pipstream:admin-url */
class AdminUrl extends Command
{
    protected $signature = 'pipstream:admin-url';

    protected $description = 'Print the hidden admin console address (PS_ADMIN_PATH)';

    public function handle(): int
    {
        $this->line('Admin sign-in: '.AdminPath::url('login'));
        if (! AdminPath::configured()) {
            $this->warn('PS_ADMIN_PATH is not set (or shorter than 16 characters): this path is derived from APP_KEY.');
            $this->line('Set PS_ADMIN_PATH in .env to choose your own, then run `php artisan route:cache` if routes are cached.');
        }

        return self::SUCCESS;
    }
}
