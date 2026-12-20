# Telegram alerts and server monitoring

Real-time alerts in a private Telegram channel about customer activity, security events,
application errors and server health on the VPS.

## How it works

```
 Website (PHP-FPM)                                   VPS
 ─────────────────                                   ───
 auth + model events ─┐                              systemd: fashionstore-monitor.service
 exception handler ───┼─► AlertManager ─► Telegram     └─ php artisan monitor:run (as www-data, every 60 s)
 MonitorRequests ─────┘      │    ▲                        ├─ CPU, RAM, disk, load, uptime/reboot (/proc)
 (5xx, 403, slow)            │    │                        ├─ network, website, database, SSL, job queue
                             ▼    │                        ├─ HealthMonitor: thresholds → state → alerts
                       spool (files) ◄── resends ──────────┘  (and resends spooled alerts each minute)
```

* **One place for all alerts:** `App\Monitoring\AlertManager` switches alert types on and off, holds back
  duplicates, limits the rate (20 a minute), formats messages, sends them, spools failures, and logs every one.
* **Never in the visitor's way:** in a web request the message goes out *after* the response
  (`defer()`), with a 5 s timeout and up to 3 attempts. Every handler is wrapped in try/catch: a Telegram
  outage cannot break registration, login or checkout. Undelivered alerts go to
  `storage/app/monitoring/spool/` and the monitor service resends them (for up to 24 h), marked "Delayed".
* **Works when MySQL is down:** dedupe counters, spool and monitor state are files, not database rows.
* **Existing code untouched:** customer and security alerts hang off Laravel's own events
  (`Registered`, `Login`, `Failed`, `PasswordResetLinkSent`, `PasswordReset`) and model events
  (`User` updated, `ContactMessage` / `PriceEnquiry` created). No controller was changed.

### What is never sent

Passwords, reset links/tokens, OTP / 2FA codes, session ids, cookies, query strings, exception messages
(they can contain SQL or customer data), database credentials, the bot token. Endpoints are shown as the
route pattern (`POST /reset-password/{token}`), not the real URL. Customer-typed text is HTML-escaped.
For an error the alert gives the exception class and file:line. The full error is in
`storage/logs/laravel.log` at the same time.

### Impact on the running site

* About 1 ms of extra work per request. Telegram calls happen after the response has been sent.
* The monitor service: one PHP process, about 30–40 MB RAM, about 1 s of CPU a minute.
  systemd caps it at 20 % CPU and 192 MB.
* The website check fetches the home page once a minute. That is 1,440 requests a day, all marked
  `FashionStore-Monitor/1.0`.
* Deploys: while the site is in maintenance mode the website check is paused, so a deploy does not
  trigger "Website DOWN". `scripts/server-deploy.sh` restarts the monitor so it runs the new code.

## Severity levels

| Level | Icon | Used for |
|---|---|---|
| INFO | ℹ️ | normal customer activity, admin sign-in, daily summary |
| WARNING | ⚠️ | thresholds exceeded, suspicious activity, single HTTP 500s, failed jobs |
| CRITICAL | 🚨 | website down, database failure, high 5xx error rate, critical thresholds |
| RESOLVED | ✅ | a problem from the server monitor is back to normal |

## Alert types

Switch any of these off with `TELEGRAM_ALERTS_DISABLED` (comma separated; `customer.*` turns a whole group off).

| Type | Severity | When |
|---|---|---|
| `customer.registered` | INFO | new customer account |
| `customer.login` | INFO | customer signs in (once per customer per IP per 30 min) |
| `customer.login_failed` | INFO | wrong password / unknown e-mail on the shop sign-in |
| `customer.password_reset_requested` | INFO | reset link e-mailed |
| `customer.password_reset_completed` | INFO | password set through the e-mailed link |
| `customer.profile_updated` | INFO | name, e-mail, phone, newsletter consent or password changed (lists *which* fields; by customer or staff) |
| `customer.contact_message` | INFO | contact form message |
| `customer.price_enquiry` | INFO | "Ask for price" enquiry or enquiry list |
| `security.failed_login_burst` | WARNING | ≥ 5 failed sign-ins from one IP in 10 min |
| `security.credential_stuffing` | WARNING | ≥ 3 different accounts tried from one IP in 10 min |
| `security.login_after_failures` | WARNING | successful sign-in from an IP that just had repeated failures |
| `security.admin_login` | INFO | staff/admin signs in to /admin |
| `security.admin_new_ip` | WARNING | staff/admin signs in from an IP not seen in 30 days |
| `security.admin_login_failed` | WARNING | wrong password for a staff/admin account |
| `security.admin_2fa_failed` | WARNING | wrong authenticator/recovery code after a correct staff/admin password (once per 10 min per account + IP) |
| `security.admin_locked` | CRITICAL | staff/admin account locked after too many failed sign-ins (unlock: People › Users, or `php artisan admin:unlock`) |
| `security.admin_password_reset` | WARNING | password reset requested/done for a staff/admin account |
| `security.unauthorized` | WARNING | /admin refused (403), customer account used on admin sign-in, or ≥ 10 refused requests from one IP |
| `app.exception` | WARNING | HTTP 500 on a page (once per error location per 15 min) |
| `app.api` | WARNING | HTTP 500 on an AJAX/JSON/Livewire request |
| `app.database` | CRITICAL | a request failed because the database could not be reached |
| `app.error_rate` | CRITICAL | ≥ 10 responses with HTTP 5xx in 5 min |
| `app.slow_response` | WARNING | a request took ≥ 3 s (images and Livewire uploads excluded) |
| `app.job_failed` | WARNING | a queued background job failed |
| `server.cpu` `server.ram` `server.disk` `server.load` | WARNING / CRITICAL | thresholds below |
| `server.website` | CRITICAL | home page not answering 2xx (2 checks in a row) |
| `server.website_slow` | WARNING | home page takes ≥ 3 s (3 checks in a row) |
| `server.database` | CRITICAL | MySQL connection fails (2 checks in a row) |
| `server.network` | CRITICAL | no outside host reachable (sent when the network is back, marked Delayed) |
| `server.ssl` | WARNING / CRITICAL | certificate expires in ≤ 30 / ≤ 7 days, or can't be read |
| `server.queue` | WARNING | database-queue jobs waiting > 15 min (no worker running) |
| `server.reboot` | WARNING | the server restarted |
| `server.daily_summary` | INFO | daily status at 09:00 Dhaka time |

### Avoiding repeated alerts

* Server checks alert only when their level changes (ok → warning → critical → ok). The new level must
  hold for several checks in a row first: CPU and load 3, RAM, website and database 2. This stops
  short spikes from alerting. A return to ok sends a ✅ RESOLVED message with how long the problem lasted.
  A problem that stays CRITICAL is repeated every 6 h (`MONITOR_REMINDER_MINUTES`, 0 = never).
* App and security alerts have a dedupe key. The same key again within its window (15 min by default) is
  held back and counted. The next alert that gets through says "Similar alerts held back: N".
* At most 20 messages a minute. Any more wait in the spool.

## Environment variables

Only the first two are required. All go in `/var/www/fashionstore/.env`. Run
`php artisan config:cache` after any change (deploys do it).

| Variable | Default | Meaning |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | — | bot token from @BotFather (**secret**) |
| `TELEGRAM_CHAT_ID` | — | channel id (`-100…`) or `@channelname` |
| `MONITORING_ENABLED` | `true` | master switch for all alerts |
| `TELEGRAM_ALERTS_DISABLED` | empty | alert types to switch off, e.g. `customer.login,server.daily_summary` |
| `MONITORING_MASK_EMAILS` | `false` | `true` shows customer e-mails as `j***@gmail.com` |
| `MONITORING_TIMEZONE` | `Asia/Dhaka` | timezone of alert timestamps |
| `MONITORING_DEDUPE_SECONDS` | `900` | default duplicate window |
| `TELEGRAM_MAX_PER_MINUTE` | `20` | flood limit |
| `TELEGRAM_TIMEOUT` / `TELEGRAM_ATTEMPTS` | `5` / `3` | per-attempt timeout (s) and attempts |
| `SECURITY_FAILED_LOGIN_THRESHOLD` | `5` | failed sign-ins per IP … |
| `SECURITY_FAILED_LOGIN_WINDOW` | `600` | … within this many seconds |
| `SECURITY_STUFFING_ACCOUNTS` | `3` | different accounts per IP in the window |
| `SECURITY_UNAUTHORIZED_THRESHOLD` | `10` | 403s per IP in the window (outside /admin) |
| `SECURITY_ADMIN_KNOWN_IP_DAYS` | `30` | how long a staff IP counts as known |
| `MONITORING_SLOW_RESPONSE_MS` | `3000` | slow request limit |
| `MONITORING_ERROR_RATE_THRESHOLD` | `10` | 5xx responses per 5 min = CRITICAL |
| `MONITOR_INTERVAL` | `60` | seconds between server checks |
| `MONITOR_CPU_WARNING` / `_CRITICAL` | `70` / `90` | % |
| `MONITOR_RAM_WARNING` / `_CRITICAL` | `80` / `90` | % (MemAvailable based, like `free`) |
| `MONITOR_DISK_WARNING` / `_CRITICAL` | `80` / `90` | % |
| `MONITOR_DISK_PATHS` | `/` | mount points to check |
| `MONITOR_LOAD_WARNING` / `_CRITICAL` | `2.0` / `4.0` | 5-min load average per CPU core |
| `MONITOR_SSL_HOSTS` | host of `APP_URL` | e.g. `omrtexfashions.com,mail.omrtexfashions.com` |
| `MONITOR_SSL_WARNING_DAYS` / `_CRITICAL_DAYS` | `30` / `7` | days before expiry |
| `MONITOR_WEBSITE_URLS` | `APP_URL` + `/` | pages to fetch each minute |
| `MONITOR_WEBSITE_TIMEOUT` / `MONITOR_WEBSITE_SLOW_MS` | `15` / `3000` | down / slow limits |
| `MONITOR_NETWORK_TARGETS` | `1.1.1.1:443,8.8.8.8:53` | hosts used to test the server's own connection |
| `MONITOR_QUEUE_BACKLOG_MINUTES` | `15` | queue backlog limit |
| `MONITOR_REMINDER_MINUTES` | `360` | repeat an unresolved CRITICAL |
| `MONITOR_DAILY_SUMMARY_HOUR` | `9` | hour (Dhaka) of the daily summary; empty = off |
| `MONITOR_HOSTNAME` | system hostname | name shown in server alerts |

Other settings (the confirm counts, the slow-path exclusions) are in `config/monitoring.php`.

## Setting up the bot and channel

1. In Telegram, open **@BotFather**, send `/newbot`, choose a name and a username ending in `bot`.
   Copy the token it gives you. It is a password: don't paste it into chats, tickets or git.
2. Create a **private channel** (New Channel → Private), e.g. "OMR TEX Alerts".
3. Channel → Administrators → Add Admin → search the bot's username → allow **Post Messages** only.
4. Find the channel id:
   * forward any post from the channel to **@userinfobot** (or @RawDataBot); it shows `-100…`; or
   * post something in the channel, then on the server run
     `curl -s "https://api.telegram.org/bot<TOKEN>/getUpdates"` and look for `"chat":{"id":-100…`.
5. Put both values in the server `.env` (see Installation).
6. Optional: in @BotFather → `/mybots` → your bot → Bot Settings → Allow Groups → **off**, so nobody can
   add it elsewhere.

## Installation (on the VPS)

The code arrives with a normal deploy (`scripts/deploy.ps1` from the PC). Then once, as root:

```bash
cd /var/www/fashionstore
nano .env                     # add TELEGRAM_BOT_TOKEN=…  and  TELEGRAM_CHAT_ID=-100…
sudo bash scripts/monitor/install.sh
```

`install.sh` does the following:

* sets `.env` to `root:www-data` with mode `640` (root can write it; the site and the monitor can only read it);
* creates the monitor's folders;
* caches the config;
* runs `telegram:test`;
* installs and enables both systemd units, and starts the monitor.

It is safe to run again.

The monitor needs no new firewall port. It only makes outgoing connections, to Telegram, the site's
own domain, and the network test hosts.

## Managing the service

```bash
systemctl status fashionstore-monitor          # running? last lines of output
journalctl -u fashionstore-monitor -f          # live output
systemctl restart fashionstore-monitor         # after changing .env (run php artisan config:cache first)
systemctl stop fashionstore-monitor            # pause server monitoring (app alerts keep working)
systemctl disable --now fashionstore-monitor   # turn off and don't start at boot
systemctl reset-failed fashionstore-monitor    # after it gave up (you'll have had a Telegram notice)

tail -f storage/logs/telegram-$(date +%F).log  # every alert sent / held back / failed
ls storage/app/monitoring/spool | wc -l        # alerts waiting to be resent
cat storage/app/monitoring/state.json          # current level of each check
```

Run artisan commands as `www-data`, not root, so files they create stay writable by the site:
`sudo -u www-data php artisan …`.

To switch **all** Telegram alerts off quickly: set `MONITORING_ENABLED=false` in `.env`, then run
`php artisan config:cache && systemctl reload php8.4-fpm && systemctl restart fashionstore-monitor`.

## Testing

Automated tests (on the PC): `php artisan test --filter=TelegramAlertsTest`. They cover:

* the registration, login and failed-login alerts, and that passwords and session ids are never sent;
* failed-login burst and credential stuffing;
* admin sign-in, unauthorized /admin access, and the profile-update alert;
* the contact message alert, switching alert types off, and duplicate suppression;
* a Telegram outage during login (login still works; the alert is spooled, then resent);
* the bot token never reaching the logs or the spool;
* HTTP 500 alerts (no exception message, no URL token) and the CRITICAL database-failure alert;
* CPU confirmation, no repeats and recovery; website and database down, then recovered;
* RAM simulation through the command.

On the server, after installing:

| Test | How |
|---|---|
| Telegram connectivity | `sudo -u www-data php artisan telegram:test --samples` |
| Registration alert | register a test customer on the live site |
| Login alerts | sign in with it; then sign in with a wrong password |
| Failed-login burst | wrong password 5× within 10 min |
| CPU / RAM thresholds | `sudo -u www-data php artisan monitor:run --simulate="cpu=95,ram=92"` |
| Recovery | `sudo -u www-data php artisan monitor:run --simulate="cpu=10,ram=40"` → two ✅ messages |
| Duplicate suppression | run the first simulation twice in a row → the second sends nothing |
| Website down | `--simulate="website=down"`, then `--simulate="website=up"` |
| Database down | `--simulate="database=down"`, then `--simulate="database=up"` |
| Disk / SSL / reboot | `--simulate="disk=91"`, `--simulate="ssl=5"`, `--simulate="reboot"` |
| Real CPU load (optional) | `timeout 300 sha256sum /dev/zero` (≈ 4 min at 100 % on 1 core) → alert after 3 min, recovery 3 min after it stops |
| Real outage (optional, takes the site down!) | `systemctl stop php8.4-fpm` for 3 min → "Website DOWN", then `start` → recovery |
| Restart persistence | `systemctl restart fashionstore-monitor`; `systemctl is-enabled fashionstore-monitor` = `enabled` |
| Reboot persistence | `reboot` → after boot, a "Server restarted" alert arrives, and `systemctl status` shows it running |
| Fallback notice | `systemctl start fashionstore-monitor-failed` → plain "monitor service stopped" message |

Simulations use their own state file and are labelled `[SIMULATION]`. They never affect the live
service's state. Clear it with `php artisan monitor:run --reset-simulation`.

## Rollback

* **Pause only:** `MONITORING_ENABLED=false`, then run the commands above. Nothing else changes.
* **Remove the service:**
  ```bash
  systemctl disable --now fashionstore-monitor
  rm /etc/systemd/system/fashionstore-monitor.service /etc/systemd/system/fashionstore-monitor-failed.service
  systemctl daemon-reload
  rm -rf /var/www/fashionstore/storage/app/monitoring /var/www/fashionstore/storage/framework/cache/monitoring
  ```
* **Remove the code:** revert the commit that added it and deploy as usual. The app then behaves exactly
  as before. The `TELEGRAM_*` lines left in `.env` are ignored.
* **Revoke the bot:** @BotFather → `/mybots` → bot → API Token → Revoke (do this if the token ever leaks).

## Files

Created:

* `config/monitoring.php`: all settings
* `app/Monitoring/Alert.php`, `Severity.php`: the message and its level
* `app/Monitoring/AlertManager.php`: the central dispatcher (switches, dedupe, rate limit, format, log)
* `app/Monitoring/TelegramClient.php`: Bot API calls, retries, token scrubbing
* `app/Monitoring/AlertSpool.php`: file queue for undelivered alerts
* `app/Monitoring/RequestContext.php`: safe request facts (IP, device, route pattern)
* `app/Monitoring/Listeners/ActivityAlerts.php`: customer and security alerts
* `app/Monitoring/Listeners/ErrorAlerts.php`: exceptions, database failures, failed jobs
* `app/Monitoring/Http/MonitorRequests.php`: 5xx / error rate, 403, slow responses
* `app/Monitoring/Server/ServerProbe.php`: reads CPU, RAM, disk, load, network, site, SSL, DB
* `app/Monitoring/Server/HealthMonitor.php`: thresholds, state machine, recovery, daily summary
* `app/Console/Commands/MonitorRun.php`: `monitor:run` (service, `--once`, `--simulate`)
* `app/Console/Commands/TelegramTest.php`: `telegram:test`
* `app/Providers/MonitoringServiceProvider.php`
* `deploy/systemd/fashionstore-monitor.service`, `deploy/systemd/fashionstore-monitor-failed.service`
* `scripts/monitor/install.sh`, `scripts/monitor/notify-failure.sh`
* `tests/Feature/TelegramAlertsTest.php`
* `docs/MONITORING.md`

Modified:

* `bootstrap/providers.php`: registers the provider
* `bootstrap/app.php`: adds the request middleware and the exception report hook
* `config/logging.php`: adds the `telegram` log channel (`storage/logs/telegram-YYYY-MM-DD.log`, 30 days)
* `scripts/server-deploy.sh`: restarts the monitor after a deploy
* `.env.example`: adds the new variables
