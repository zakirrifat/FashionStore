<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one place every Telegram alert goes through:
 * on/off per alert type, duplicate suppression, flood limit, formatting, delivery, spool, log.
 *
 * Nothing here may ever throw into the caller: a Telegram problem must not break a
 * registration, a login or an error page.
 */
class AlertManager
{
    private ?Repository $cache = null;

    public function __construct(
        private TelegramClient $telegram,
        private AlertSpool $spool,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('monitoring.enabled') && $this->telegram->configured();
    }

    public function typeEnabled(string $type): bool
    {
        foreach ((array) config('monitoring.disabled', []) as $pattern) {
            if ($pattern === $type || Str::is($pattern, $type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Queue an alert. In a web request it is sent after the response has gone to the visitor;
     * in the console (monitor service, artisan) at once. $now = send at once in any case
     * (use it from middleware terminate(), where deferred work has already run).
     */
    public function send(Alert $alert, bool $now = false): void
    {
        try {
            if (! $this->enabled() || ! $this->typeEnabled($alert->type)) {
                return;
            }

            if ($alert->dedupeKey !== null) {
                $key = 'mon:dedupe:'.sha1($alert->dedupeKey);
                $ttl = $alert->dedupeSeconds ?? (int) config('monitoring.dedupe_seconds', 900);

                if (! $this->cache()->add($key, 1, $ttl)) {
                    $this->cache()->add($key.':held', 0, 86400);
                    $this->cache()->increment($key.':held');
                    $this->log('suppressed', $alert);

                    return;
                }
                if ($held = (int) $this->cache()->pull($key.':held', 0)) {
                    $alert->field('Similar alerts held back', $held.' since the last one');
                }
            }

            // headers_sent(): we are already past the response (inside a deferred callback or
            // terminate()), where newly deferred work would never run — so send now.
            if ($now || app()->runningInConsole() || headers_sent()) {
                $this->deliver($alert);
            } else {
                defer(fn () => $this->deliver($alert))->always();
            }
        } catch (\Throwable $e) {
            $this->logFailure('could not queue alert: '.$this->telegram->scrub($e->getMessage()), $alert);
        }
    }

    /** Send now. Retryable failures go to the spool; returns true when delivered. */
    public function deliver(Alert $alert, bool $fromSpool = false): bool
    {
        try {
            // Flood limit: past N messages a minute, the rest waits for the monitor service.
            $minuteKey = 'mon:rate:'.intdiv(time(), 60);
            $this->cache()->add($minuteKey, 0, 120);
            $sent = (int) $this->cache()->increment($minuteKey);
            if ($sent > max(1, (int) config('monitoring.telegram.max_per_minute', 20))) {
                if (! $fromSpool) {
                    $this->spool->push($alert, 'flood limit');
                    $this->log('spooled (flood limit)', $alert);
                }

                return false;
            }

            $result = $this->telegram->send($this->format($alert), app()->runningInConsole() ? 30 : 5);

            if ($result['ok']) {
                $this->log('sent', $alert);

                return true;
            }

            if ($result['retryable'] && ! $fromSpool) {
                $this->spool->push($alert, (string) $result['error']);
                $this->logFailure('failed, spooled for retry: '.$result['error'], $alert);
            } elseif (! $fromSpool) {
                $this->logFailure('failed: '.$result['error'], $alert);
            }
        } catch (\Throwable $e) {
            if (! $fromSpool) {
                $this->spool->push($alert, 'exception');
            }
            $this->logFailure('failed: '.$this->telegram->scrub($e->getMessage()), $alert);
        }

        return false;
    }

    /** Resend spooled alerts (called by the monitor service every minute). */
    public function flushSpool(int $max = 10): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $delivered = 0;
        $maxAge = (int) config('monitoring.spool_max_age_hours', 24) * 3600;

        foreach ($this->spool->files($max) as $file) {
            $item = $this->spool->read($file);
            if ($item === null || time() - $item['queued_at'] > $maxAge) {
                $this->spool->remove($file);
                $this->logFailure('dropped from spool (unreadable or older than '.($maxAge / 3600).'h)', $item['alert'] ?? null);

                continue;
            }

            $alert = $item['alert'];
            $alert->field('Delayed', 'queued '.$this->time(CarbonImmutable::createFromTimestamp($item['queued_at'])));

            if (! $this->deliver($alert, fromSpool: true)) {
                break; // Telegram still unreachable (or flood limit): try again next minute.
            }
            $this->spool->remove($file);
            $delivered++;
        }

        return $delivered;
    }

    public function format(Alert $alert): string
    {
        $e = fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $icon = $alert->recovery ? '✅' : $alert->severity->icon();
        $label = $alert->recovery ? 'RESOLVED' : $alert->severity->value;

        $lines = [$icon.' <b>'.$label.'</b> · '.$e($alert->title), ''];
        foreach ($alert->fields as $name => $value) {
            $value = Str::limit($value, 600);
            $lines[] = '<b>'.$e($name).':</b> '.(str_contains($value, "\n") ? "\n" : '').$e($value);
        }
        $lines[] = '';
        $lines[] = '🏷 '.$e((string) config('monitoring.app_name')).' · '.$e($alert->source).' · <code>'.$e($alert->type).'</code>';
        $lines[] = '🕒 '.$e($this->time(CarbonImmutable::now()));

        return Str::limit(implode("\n", $lines), 4000);
    }

    /** "15 Dec 2026, 14:03:12 (Asia/Dhaka)". */
    public function time(CarbonImmutable $time): string
    {
        $tz = (string) config('monitoring.timezone', 'Asia/Dhaka');

        return $time->setTimezone($tz)->format('d M Y, H:i:s').' ('.$tz.')';
    }

    /** Dedupe counters and limits; files by default, so they work while MySQL is down. */
    public function cache(): Repository
    {
        if ($this->cache === null) {
            $store = config('monitoring.cache_store');
            $this->cache = $store
                ? Cache::store($store)
                : Cache::build(['driver' => 'file', 'path' => storage_path('framework/cache/monitoring')]);
        }

        return $this->cache;
    }

    /** Mask an address as j***@gmail.com when MONITORING_MASK_EMAILS is on. */
    public function email(?string $email): ?string
    {
        if (blank($email) || ! config('monitoring.mask_emails')) {
            return $email;
        }
        [$user, $domain] = array_pad(explode('@', (string) $email, 2), 2, '');

        return mb_substr($user, 0, 1).'***@'.$domain;
    }

    private function log(string $status, Alert $alert): void
    {
        try {
            Log::channel('telegram')->info($status, ['type' => $alert->type, 'severity' => $alert->severity->value, 'title' => $alert->title]);
        } catch (\Throwable) {
            // Logging must never break the caller either.
        }
    }

    private function logFailure(string $status, ?Alert $alert): void
    {
        try {
            Log::channel('telegram')->warning($status, $alert ? ['type' => $alert->type, 'severity' => $alert->severity->value, 'title' => $alert->title] : []);
        } catch (\Throwable) {
        }
    }
}
