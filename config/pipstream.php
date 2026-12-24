<?php

return [
    // Redis Streams shared with the Python engine (ps:stream:<topic>)
    'stream_prefix' => env('PS_STREAM_PREFIX', 'ps'),
    'stream_maxlen' => (int) env('PS_STREAM_MAXLEN', 100000),
    'consumer_group' => 'laravel',

    // Public halves of the engine's sealed-box keys. Laravel can seal secrets to these but
    // can never open them: only the engine worker with the private key can.
    'intake_public_key' => env('PS_INTAKE_PUBLIC_KEY'),
    'executor_public_key' => env('PS_EXECUTOR_PUBLIC_KEY'),

    // Engine's internal HTTP (parse preview). Private compose network only.
    // The address the PipStream EA calls. Empty: the address the customer downloaded it from.
    'ea_url' => env('PS_EA_URL'),

    // Where links in emails point (password reset, welcome). Empty: APP_URL. In production a
    // local APP_URL falls back to https://pips.stream (App\Pipstream\PublicUrl).
    'public_url' => env('PS_PUBLIC_URL'),

    // Redis without an ACL file (NanoDeploi's managed Redis): `php artisan pipstream:redis-user`
    // logs in with the host's own Redis password and creates Laravel's ACL user "laravel"
    // (rules in resources/redis/laravel.acl, generated from the engine's permissions.py).
    'redis_laravel_password' => env('PS_REDIS_PASSWORD_LARAVEL'),
    'redis_admin' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env('REDIS_PORT', 6379),
        'username' => env('PS_REDIS_ADMIN_USERNAME'),
        'password' => env('PS_REDIS_ADMIN_PASSWORD', env('REDIS_PASSWORD')),
    ],

    'engine_url' => env('PS_ENGINE_URL', 'http://engine:8001'),

    // How long a web request waits for the engine to answer a Telegram login step
    'telegram_wait_seconds' => (float) env('PS_TELEGRAM_WAIT_SECONDS', 12),

    // The PipStream bot (@pip_stream_bot, Telegram Bot API): alerts, buttons, support. A separate bot,
    // never a reader account. Normally set in Admin → Telegram bot (stored encrypted); these are the fallback.
    'bot_token' => env('PS_TELEGRAM_BOT_TOKEN'),
    'bot_username' => env('PS_TELEGRAM_BOT_USERNAME', 'pip_stream_bot'),
    'bot_webhook_secret' => env('PS_TELEGRAM_BOT_WEBHOOK_SECRET'),
    // When the evening summary goes out (server time, UTC)
    'bot_daily_at' => env('PS_BOT_DAILY_AT', '17:00'),

    // Payments
    'paystack_secret' => env('PAYSTACK_SECRET_KEY'),
    'paystack_currency' => env('PAYSTACK_CURRENCY', 'USD'),

    // Prices are in US dollars and that is what's billed. A customer may choose to see an estimate in
    // their own currency, converted with live rates from fx_url (USD base, no key; cached fx_cache_minutes,
    // the last good rates kept for fx_stale_days if the API is down, then prices show in USD only).
    'fx_url' => env('PS_FX_URL', 'https://open.er-api.com/v6/latest/USD'),
    'fx_cache_minutes' => (int) env('PS_FX_CACHE_MINUTES', 360),
    'fx_stale_days' => (int) env('PS_FX_STALE_DAYS', 7),

    // Free for life (Lifetime plan, Pro limits): comma-separated emails, kept in .env
    'lifetime_emails' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)),
        explode(',', (string) env('PS_LIFETIME_EMAILS', ''))))),

    // May run the trading algorithm while it is locked for testing (the superadmin always may). Read once,
    // by the migration that adds users.algo_access; after that it is a switch on Admin -> customer.
    'algorithm_emails' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)),
        explode(',', (string) env('PS_ALGORITHM_EMAILS', 'felixkiptor@gmail.com,felixkiprono@yahoo.com'))))),

    // Founding members: the first N customers to sign up are free for life with every feature
    'founding_slots' => (int) env('PS_FOUNDING_SLOTS', 10),

    // Superadmin, created or updated by the migration / `php artisan db:seed --class=SuperadminSeeder --force`.
    // The password is read from the environment only, never committed.
    'superadmin_email' => env('PS_SUPERADMIN_EMAIL', 'felixkiprono@yahoo.com'),
    'superadmin_password' => env('PS_SUPERADMIN_PASSWORD'),
    // The admin console's hidden path (letters, digits, dashes; 16+ characters). Empty: one derived
    // from APP_KEY. /admin and /superadmin answer 404. `php artisan pipstream:admin-url` prints it.
    'admin_path' => env('PS_ADMIN_PATH'),

    // Terms of Service, Privacy Policy and Risk Disclosure: the version a customer accepts at sign-up
    // (stored on users.terms_version). Change it together with the "Last updated" date in web/src/screens/Legal.tsx.
    'terms_version' => '2026-12-14.3',
    // Each document's current version (App\Pipstream\Legal). A customer who accepted an older version
    // of a required one is asked to review the new one in the app (copying keeps working meanwhile).
    'legal_versions' => ['terms' => '2026-12-14.3', 'privacy' => '2026-12-14.3', 'risk' => '2026-12-14.3',
        'founding' => '2026-12-14', 'cookies' => '2026-12-14'],

    // Hosted MetaTrader waitlist terms (web/src/screens/app/Hosting.tsx). Change the version whenever
    // the wording there changes; each request stores the version the customer accepted.
    'hosting_terms_version' => '2026-12-14',

    // Watchdog alerts (a worker, the engine or a customer's MetaTrader stopped; errors spiking):
    // comma-separated emails. Empty: the superadmin email above.
    'alert_emails' => env('PS_ALERT_EMAILS', ''),

    // Retention (days). Sign-in history and ended sessions; the admin audit log; customer feedback
    // after it is closed. Pruned daily by `php artisan pipstream:prune-security`.
    'login_history_days' => (int) env('PS_LOGIN_HISTORY_DAYS', 180),
    'audit_retention_days' => (int) env('PS_AUDIT_RETENTION_DAYS', 730),

    // Beta: shown across the app
    'beta' => (bool) env('PS_BETA', true),

    // New customers start here
    'default_plan' => env('PS_DEFAULT_PLAN', 'trial'),
    'trial_days' => (int) env('PS_TRIAL_DAYS', 14),

    // Landing page visitors: location from the visitor's IP. Uses Cloudflare's country header when
    // present, otherwise ipinfo.io (token optional, free tier 50k lookups a month). '' turns lookups off.
    'geo_provider' => env('PS_GEO_PROVIDER', 'ipinfo'),
    'ipinfo_token' => env('PS_IPINFO_TOKEN'),
];
