<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Pipstream\AdminPath;
use App\Pipstream\Bot\BotSettings;
use App\Pipstream\EngineHealth;
use App\Pipstream\MailSettings;
use App\Pipstream\Security\Google\GoogleClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Go-live check on the server, after a deploy:   php artisan pipstream:preflight
 * Every line is PASS, WARN (works, but something is missing) or FAIL (fix before customers use it).
 * Exits 1 when anything fails. Prints no secrets, only whether they are set.
 * The outside view (HTTPS, pages, EA download) is scripts/smoke-prod.sh.
 */
class Preflight extends Command
{
    protected $signature = 'pipstream:preflight';

    protected $description = 'Check this server is ready for customers: settings, database, Redis, engine, mail, Telegram bot';

    private int $fails = 0;

    private int $warns = 0;

    public function handle(): int
    {
        $prod = app()->environment('production');
        $this->check('APP_ENV is production', $prod, 'warn', 'APP_ENV='.app()->environment());
        $this->check('APP_DEBUG is off', ! config('app.debug'), 'fail', 'APP_DEBUG=true shows stack traces to visitors');
        $this->check('APP_KEY is set', (bool) config('app.key'), 'fail', 'run php artisan key:generate --show and set APP_KEY');
        $url = (string) config('app.url');
        $this->check('APP_URL is https', str_starts_with($url, 'https://'), 'fail', "APP_URL={$url}");
        $this->check('Secure session cookie', (bool) config('session.secure'), 'fail', 'set SESSION_SECURE_COOKIE=true');

        $db = false;
        try {
            DB::select('select 1');
            $db = true;
            $this->check('Database answers', true);
            Artisan::call('migrate:status', ['--pending' => true]);
            $pending = preg_match_all('/\bPending\b/', Artisan::output());
            $this->check('Database migrations are up to date', $pending === 0, 'fail', "{$pending} pending: run php artisan migrate --force");
        } catch (Throwable $e) {
            $this->check('Database answers', false, 'fail', mb_substr($e->getMessage(), 0, 160));
        }
        try {
            Redis::connection()->ping();
            $this->check('Redis answers', true);
        } catch (Throwable $e) {
            $this->check('Redis answers', false, 'fail', mb_substr($e->getMessage(), 0, 160).' (did php artisan pipstream:redis-user run?)');
        }

        $engine = EngineHealth::check();
        $this->check('Engine answers', $engine['reachable'] && $engine['ok'], 'fail', $engine['error'] ?? 'engine health is not ok (Admin > System > Test engine)');
        if ($engine['reachable']) {
            $this->check('Engine runs the same code as the site', $engine['same_code'] !== false, 'warn', 'the engine was not rebuilt with this deploy');
        }
        $missing = array_keys(array_filter(['PS_INTAKE_PUBLIC_KEY' => ! config('pipstream.intake_public_key'),
            'PS_EXECUTOR_PUBLIC_KEY' => ! config('pipstream.executor_public_key')]));
        // only accounts with a saved login (hosted MetaTrader) need the executor's; MetaTrader with our EA doesn't
        $this->check('Engine public keys are set', ! $missing, 'fail', implode(' and ', $missing)
            .' missing in the site .env. Run `pipstream public-keys` in the engine container to see them; don\'t make new keys');

        $mail = MailSettings::present();
        $this->check('Email goes out through Resend', $mail['source'] !== 'none', 'fail', "mailer is {$mail['mailer']}: set the Resend key in Admin > Email or RESEND_API_KEY");
        $this->check('Bot token is set', (bool) BotSettings::token(), 'fail', 'PS_TELEGRAM_BOT_TOKEN or Admin > Bot');
        $this->check('Bot webhook secret is set', (bool) BotSettings::secret(), 'fail', 'PS_TELEGRAM_BOT_WEBHOOK_SECRET');

        $this->check('Admin path is set', AdminPath::configured(), 'warn', 'PS_ADMIN_PATH not set: the path is derived from APP_KEY (php artisan pipstream:admin-url)');
        if ($db) {
            $email = strtolower(trim((string) config('pipstream.superadmin_email')));
            $super = User::whereRaw('lower(email) = ?', [$email])->where('role', 'superadmin')->first();
            $this->check('Superadmin account exists', (bool) $super, 'fail', 'set PS_SUPERADMIN_PASSWORD, then php artisan pipstream:superadmin --seed');
            if ($super) {
                $this->check('Superadmin authenticator is set up', $super->totp_confirmed_at !== null, 'warn', 'sign in at the admin path once to set it up');
            }
        }

        $this->check('Google sign-in configured', app(GoogleClient::class)->configured(), 'warn', 'optional: Admin > Sign-in or PS_GOOGLE_CLIENT_ID/SECRET');
        $this->check('ipinfo token set', (bool) config('pipstream.ipinfo_token'), 'warn', 'optional: visitor countries are less precise without PS_IPINFO_TOKEN');
        $this->check('Billing switched off until legal items are settled', ! config('billing.enabled'), 'warn',
            'BILLING_ENABLED=true: check docs/legal-open-items.md (provider, refund policy) are done');

        if ($db) {
            $open = DB::table('system_alerts')->whereNull('user_id')->whereNull('resolved_at')->pluck('title');
            $this->check('No open platform incidents', $open->isEmpty(), 'warn', $open->implode('; '));
        }

        $this->newLine();
        $this->line($this->fails ? "<error> {$this->fails} FAIL </error> {$this->warns} warning(s)" : "<info>Ready.</info> {$this->warns} warning(s)");

        return $this->fails ? self::FAILURE : self::SUCCESS;
    }

    private function check(string $what, bool $ok, string $level = 'fail', string $why = ''): void
    {
        if ($ok) {
            $this->line("<info>PASS</info>  {$what}");

            return;
        }
        $level === 'fail' ? $this->fails++ : $this->warns++;
        $tag = $level === 'fail' ? '<error>FAIL</error>' : '<comment>WARN</comment>';
        $this->line("{$tag}  {$what}".($why !== '' ? "  ({$why})" : ''));
    }
}
