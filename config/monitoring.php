<?php

/*
 * Telegram alerts and server monitoring (see docs/MONITORING.md).
 *
 * Secrets (bot token, chat id) come only from .env. Everything else has a safe default
 * and can be overridden in .env; run `php artisan config:cache` (deploy does it) afterwards.
 */

$list = fn (?string $value) => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [

    // Master switch. Alerts are also off while the bot token or chat id is missing.
    'enabled' => (bool) env('MONITORING_ENABLED', true),

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),          // channel: -100… id or @channelname
        'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 5), // seconds per attempt
        'attempts' => (int) env('TELEGRAM_ATTEMPTS', 3),
        'max_per_minute' => (int) env('TELEGRAM_MAX_PER_MINUTE', 20), // more than this waits in the spool
    ],

    // Name shown on every alert, and the timezone of its timestamp.
    'app_name' => env('MONITORING_APP_NAME', env('APP_NAME', 'Laravel')),
    'timezone' => env('MONITORING_TIMEZONE', 'Asia/Dhaka'),

    // Customer e-mail addresses in alerts: false = shown in full, true = j***@gmail.com.
    'mask_emails' => (bool) env('MONITORING_MASK_EMAILS', false),

    /*
     * Alert types to switch off, comma separated; "group.*" switches off a whole group.
     * e.g. TELEGRAM_ALERTS_DISABLED="customer.login,server.daily_summary"
     * Types are listed in docs/MONITORING.md.
     */
    'disabled' => $list(env('TELEGRAM_ALERTS_DISABLED', '')),

    // Same alert (same key) again within this many seconds is held back and counted.
    'dedupe_seconds' => (int) env('MONITORING_DEDUPE_SECONDS', 900),

    // Where dedupe counters live. null = files in storage/framework/cache/monitoring,
    // which keeps working when the database is down. Tests use "array".
    'cache_store' => env('MONITORING_CACHE_STORE'),

    // Undelivered alerts (Telegram unreachable) wait here; the monitor service resends them.
    'spool_path' => storage_path('app/monitoring/spool'),
    'spool_max_age_hours' => 24,

    'security' => [
        'failed_login_threshold' => (int) env('SECURITY_FAILED_LOGIN_THRESHOLD', 5),   // per IP …
        'failed_login_window' => (int) env('SECURITY_FAILED_LOGIN_WINDOW', 600),       // … in seconds
        'stuffing_accounts_threshold' => (int) env('SECURITY_STUFFING_ACCOUNTS', 3),   // different e-mails from one IP in the window
        'unauthorized_threshold' => (int) env('SECURITY_UNAUTHORIZED_THRESHOLD', 10),  // 403s per IP in the window (admin area: alert at once)
        'admin_known_ip_days' => (int) env('SECURITY_ADMIN_KNOWN_IP_DAYS', 30),
    ],

    'app' => [
        'slow_response_ms' => (int) env('MONITORING_SLOW_RESPONSE_MS', 3000),
        'slow_ignore' => ['img/*', 'livewire/*', 'admin/*/export*'], // paths that are slow by design
        'error_rate_threshold' => (int) env('MONITORING_ERROR_RATE_THRESHOLD', 10), // 5xx responses …
        'error_rate_window' => 300,                                                  // … per 5 minutes = CRITICAL
    ],

    'server' => [
        'interval' => (int) env('MONITOR_INTERVAL', 60),
        'hostname' => env('MONITOR_HOSTNAME', gethostname() ?: 'server'),

        'cpu_warning' => (float) env('MONITOR_CPU_WARNING', 70),
        'cpu_critical' => (float) env('MONITOR_CPU_CRITICAL', 90),
        'ram_warning' => (float) env('MONITOR_RAM_WARNING', 80),
        'ram_critical' => (float) env('MONITOR_RAM_CRITICAL', 90),
        'disk_warning' => (float) env('MONITOR_DISK_WARNING', 80),
        'disk_critical' => (float) env('MONITOR_DISK_CRITICAL', 90),
        'disk_paths' => $list(env('MONITOR_DISK_PATHS', '/')),
        // 5-minute load average divided by the number of CPU cores.
        'load_warning' => (float) env('MONITOR_LOAD_WARNING', 2.0),
        'load_critical' => (float) env('MONITOR_LOAD_CRITICAL', 4.0),

        'ssl_hosts' => $list(env('MONITOR_SSL_HOSTS', parse_url((string) env('APP_URL'), PHP_URL_HOST) ?: '')),
        'ssl_warning_days' => (int) env('MONITOR_SSL_WARNING_DAYS', 30),
        'ssl_critical_days' => (int) env('MONITOR_SSL_CRITICAL_DAYS', 7),
        'ssl_check_every' => 6 * 3600,

        // Pages fetched each minute; any non-2xx answer or timeout = down.
        'website_urls' => $list(env('MONITOR_WEBSITE_URLS', rtrim((string) env('APP_URL'), '/').'/')),
        'website_timeout' => (int) env('MONITOR_WEBSITE_TIMEOUT', 15),
        'website_slow_ms' => (int) env('MONITOR_WEBSITE_SLOW_MS', 3000),

        // Hosts tried (TCP) to tell "our network is down" from "the site is down".
        'network_targets' => $list(env('MONITOR_NETWORK_TARGETS', '1.1.1.1:443,8.8.8.8:53')),

        // Queued jobs waiting longer than this many minutes = no worker is processing them.
        'queue_backlog_minutes' => (int) env('MONITOR_QUEUE_BACKLOG_MINUTES', 15),

        // How many checks in a row must agree before an alert (or recovery) is sent.
        'confirm' => ['cpu' => 3, 'ram' => 2, 'load' => 3, 'website' => 2, 'website_slow' => 3, 'database' => 2, 'network' => 2],

        // A problem still CRITICAL is repeated this often (minutes); 0 = never.
        'reminder_minutes' => (int) env('MONITOR_REMINDER_MINUTES', 360),

        // Daily status summary at this hour (monitoring timezone); empty = off.
        'daily_summary_hour' => env('MONITOR_DAILY_SUMMARY_HOUR', '9'),

        // The daemon restarts itself (systemd starts it again) after this many seconds.
        'max_runtime' => (int) env('MONITOR_MAX_RUNTIME', 86400),

        'state_path' => storage_path('app/monitoring/state.json'),
    ],
];
