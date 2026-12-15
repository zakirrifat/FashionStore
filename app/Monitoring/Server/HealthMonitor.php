<?php

namespace App\Monitoring\Server;

use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\AlertSpool;
use App\Monitoring\Severity;
use Carbon\CarbonImmutable;

/**
 * One monitoring pass: read the server, compare with thresholds, and alert only on changes.
 *
 * Each check has a level (ok / warning / critical). An alert is sent when the level changes and
 * the new level has held for `confirm` passes in a row; a return to ok sends a recovery message.
 * A level that stays the same sends nothing (except an optional reminder while CRITICAL).
 * The state lives in a JSON file, so restarts do not repeat alerts.
 */
class HealthMonitor
{
    private const RANK = ['ok' => 0, 'warning' => 1, 'critical' => 2];

    /** @var array<string, mixed> */
    private array $state = [];

    private bool $simulation = false;

    /** @var array<string, string> */
    private array $overrides = [];

    public function __construct(
        private ServerProbe $probe,
        private AlertManager $alerts,
        private AlertSpool $spool,
    ) {}

    /**
     * @param  array<string, string>  $overrides  simulated readings, e.g. ['cpu' => '95', 'website' => 'down']
     * @return list<array<string, mixed>> the check results of this pass (for the console output)
     */
    public function run(array $overrides = [], ?string $statePath = null): array
    {
        $this->overrides = $overrides;
        $this->simulation = $overrides !== [];
        $path = $statePath ?? (string) config('monitoring.server.state_path');
        $this->state = $this->load($path);

        $results = $this->collect();
        foreach ($results as $result) {
            $this->evaluate($result);
        }
        $this->checkReboot();
        if (! $this->simulation) {
            $this->dailySummary($results);
        }

        $this->save($path);

        return $results;
    }

    /* ───────── Readings ───────── */

    /** @return list<array<string, mixed>> */
    private function collect(): array
    {
        $c = config('monitoring.server');
        $results = [];

        // CPU: average since the previous pass (or over one second on the first pass).
        $now = $this->probe->cpuTimes();
        $before = $this->state['cpu_sample'] ?? null;
        if (! $before && $now) {
            sleep(1);
            [$before, $now] = [$now, $this->probe->cpuTimes()];
        }
        $this->state['cpu_sample'] = $now;
        $cpu = $this->number('cpu', $this->probe->cpuPercent($before, $now));
        $results[] = $this->threshold('cpu', 'server.cpu', 'CPU usage', 'High CPU usage', $cpu, $c['cpu_warning'], $c['cpu_critical'], '%');

        $mem = $this->probe->memory();
        $ram = $this->number('ram', $mem['percent'] ?? null);
        $results[] = $this->threshold('ram', 'server.ram', 'RAM usage', 'High RAM usage', $ram, $c['ram_warning'], $c['ram_critical'], '%',
            $mem ? number_format($mem['used_mb']).' / '.number_format($mem['total_mb']).' MB'.($mem['swap_percent'] !== null ? ', swap '.$mem['swap_percent'].'%' : '') : null);

        foreach ($c['disk_paths'] as $path) {
            $disk = $this->probe->disk($path);
            $pct = $this->number('disk', $disk['percent'] ?? null);
            $results[] = $this->threshold('disk:'.$path, 'server.disk', 'Disk usage '.$path, 'Disk space running out on '.$path, $pct, $c['disk_warning'], $c['disk_critical'], '%',
                $disk ? $disk['used_gb'].' / '.$disk['total_gb'].' GB' : null);
        }

        $load = $this->probe->load();
        $perCore = $this->number('load', $load ? round($load[5] / max(1, $load['cores']), 2) : null);
        $results[] = $this->threshold('load', 'server.load', 'Load average (5 min, per core)', 'High system load', $perCore, $c['load_warning'], $c['load_critical'], '',
            $load ? sprintf('%.2f / %.2f / %.2f on %d core(s)', $load[1], $load[5], $load[15], $load['cores']) : null);

        // Network first: if the server itself is offline, "website down" would be misleading.
        $network = isset($this->overrides['network']) ? $this->overrides['network'] !== 'down' : $this->probe->network($c['network_targets']);
        $results[] = $this->result('network', 'server.network', 'Network connectivity', 'Network connectivity lost',
            $network === null ? null : ($network ? 'ok' : 'critical'), $network === null ? 'n/a' : ($network ? 'online' : 'no route to the internet'));

        $maintenance = app()->isDownForMaintenance() && ! $this->simulation;
        foreach ($c['website_urls'] as $url) {
            if ($url === '' || $url === '/') {
                continue;
            }
            if ($network === false || $maintenance) {
                $results[] = $this->result('website:'.$url, 'server.website', 'Website '.$url, 'Website DOWN', null, $maintenance ? 'maintenance mode (deploy)' : 'skipped (network down)');

                continue;
            }
            $site = isset($this->overrides['website'])
                ? ['up' => $this->overrides['website'] !== 'down', 'status' => null, 'ms' => (int) ($this->overrides['website_ms'] ?? 200), 'error' => 'simulated outage']
                : $this->probe->website($url, (int) $c['website_timeout']);
            $results[] = $this->result('website:'.$url, 'server.website', 'Website '.$url, 'Website DOWN',
                $site['up'] ? 'ok' : 'critical', $site['up'] ? 'up ('.$site['status'].', '.$site['ms'].' ms)' : 'down: '.$site['error']);
            if ($site['up']) {
                $slow = $site['ms'] >= (int) $c['website_slow_ms'];
                $results[] = $this->result('website_slow:'.$url, 'server.website_slow', 'Response time '.$url, 'Website responding slowly',
                    $slow ? 'warning' : 'ok', $site['ms'].' ms', 'warning ≥ '.$c['website_slow_ms'].' ms');
            }
        }

        $db = isset($this->overrides['database'])
            ? ['up' => $this->overrides['database'] !== 'down', 'ms' => 0, 'error' => 'simulated outage']
            : $this->probe->database();
        $results[] = $this->result('database', 'server.database', 'Database', 'Database connection failure',
            $db['up'] ? 'ok' : 'critical', $db['up'] ? 'connected ('.$db['ms'].' ms)' : 'cannot connect: '.$db['error']);

        foreach ($c['ssl_hosts'] as $host) {
            $results[] = $this->sslResult($host);
        }

        $backlog = $this->simulation ? null : $this->probe->queueBacklog((int) $c['queue_backlog_minutes']);
        if ($backlog !== null) {
            $results[] = $this->result('queue', 'server.queue', 'Background job queue', 'Background jobs are not being processed',
                $backlog > 0 ? 'warning' : 'ok', $backlog.' job(s) waiting > '.$c['queue_backlog_minutes'].' min', 'is the queue worker running?');
        }

        return $results;
    }

    /** @return array<string, mixed> */
    private function sslResult(string $host): array
    {
        $c = config('monitoring.server');
        $cached = $this->state['ssl'][$host] ?? null;

        if (isset($this->overrides['ssl'])) {
            $ssl = ['days' => (int) $this->overrides['ssl'], 'expires' => 'simulated', 'error' => null];
        } elseif ($cached && time() - $cached['checked_at'] < $c['ssl_check_every']) {
            $ssl = $cached['result'];
        } else {
            $ssl = $this->probe->ssl($host);
            $this->state['ssl'][$host] = ['checked_at' => time(), 'result' => $ssl];
        }

        if ($ssl['days'] === null) {
            return $this->result('ssl:'.$host, 'server.ssl', 'SSL certificate '.$host, 'SSL certificate check failed', 'warning', (string) $ssl['error']);
        }
        $level = $ssl['days'] <= $c['ssl_critical_days'] ? 'critical' : ($ssl['days'] <= $c['ssl_warning_days'] ? 'warning' : 'ok');

        return $this->result('ssl:'.$host, 'server.ssl', 'SSL certificate '.$host, $ssl['days'] < 0 ? 'SSL certificate EXPIRED' : 'SSL certificate expiring soon',
            $level, $ssl['days'].' days left (expires '.$ssl['expires'].')',
            'warning ≤ '.$c['ssl_warning_days'].' days, critical ≤ '.$c['ssl_critical_days'].' days');
    }

    private function number(string $key, ?float $real): ?float
    {
        return isset($this->overrides[$key]) ? (float) $this->overrides[$key] : $real;
    }

    /** @return array<string, mixed> */
    private function threshold(string $key, string $type, string $label, string $problem, ?float $value, float $warning, float $critical, string $unit, ?string $details = null): array
    {
        $level = $value === null ? null : ($value >= $critical ? 'critical' : ($value >= $warning ? 'warning' : 'ok'));

        return $this->result($key, $type, $label, $problem, $level, $value === null ? 'n/a' : $value.$unit,
            'warning ≥ '.$warning.$unit.', critical ≥ '.$critical.$unit, $details);
    }

    /** @return array<string, mixed> */
    private function result(string $key, string $type, string $label, string $problem, ?string $level, string $value, ?string $threshold = null, ?string $details = null): array
    {
        return compact('key', 'type', 'label', 'problem', 'level', 'value', 'threshold', 'details');
    }

    /* ───────── State machine ───────── */

    /** @param array<string, mixed> $r */
    private function evaluate(array $r): void
    {
        if ($r['level'] === null) {
            return; // unknown this pass: keep the previous state
        }
        $s = $this->state['checks'][$r['key']] ?? ['level' => 'ok', 'since' => time(), 'pending' => null, 'count' => 0, 'reminded' => null];
        $confirm = $this->simulation ? 1 : max(1, (int) (config('monitoring.server.confirm')[explode(':', $r['key'])[0]] ?? 1));

        if ($r['level'] === $s['level']) {
            $s['pending'] = null;
            $s['count'] = 0;
            $this->remind($r, $s);
        } else {
            $s['count'] = $s['pending'] === $r['level'] ? $s['count'] + 1 : 1;
            $s['pending'] = $r['level'];

            if ($s['count'] >= $confirm) {
                $this->transition($r, $s['level'], $s['since']);
                $s = ['level' => $r['level'], 'since' => time(), 'pending' => null, 'count' => 0, 'reminded' => null];
            }
        }

        $this->state['checks'][$r['key']] = $s;
    }

    /** @param array<string, mixed> $r */
    private function transition(array $r, string $from, int $since): void
    {
        $to = $r['level'];

        if ($to === 'ok') {
            $alert = $this->alert($r['type'], Severity::Info, $r['label'].' back to normal', $r)
                ->field('Was', strtoupper($from).' for '.$this->duration(time() - $since))
                ->asRecovery();
        } elseif (self::RANK[$to] < self::RANK[$from]) {
            $alert = $this->alert($r['type'], Severity::Warning, $r['problem'].' (improved from CRITICAL)', $r);
        } else {
            $alert = $this->alert($r['type'], $to === 'critical' ? Severity::Critical : Severity::Warning, $r['problem'], $r);
        }

        $this->alerts->send($alert);
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $s
     */
    private function remind(array $r, array &$s): void
    {
        $every = (int) config('monitoring.server.reminder_minutes', 0) * 60;
        if ($r['level'] !== 'critical' || $every <= 0 || $this->simulation) {
            return;
        }
        if (time() - ($s['reminded'] ?? $s['since']) >= $every) {
            $this->alerts->send($this->alert($r['type'], Severity::Critical, $r['problem'].' — still unresolved', $r)
                ->field('Since', $this->duration(time() - $s['since']).' ago'));
            $s['reminded'] = time();
        }
    }

    /** @param array<string, mixed> $r */
    private function alert(string $type, Severity $severity, string $title, array $r): Alert
    {
        return Alert::make($type, $severity, ($this->simulation ? '[SIMULATION] ' : '').$title, $this->source())
            ->field('Check', $r['label'])
            ->field('Current', $r['value'])
            ->field('Details', $r['details'])
            ->field('Thresholds', $r['threshold'])
            ->field('Server', config('monitoring.server.hostname'));
    }

    private function checkReboot(): void
    {
        $uptime = isset($this->overrides['reboot']) ? 120.0 : $this->probe->uptimeSeconds();
        if ($uptime === null) {
            return;
        }
        $boot = (int) (time() - $uptime);
        $previous = $this->state['boot_time'] ?? (isset($this->overrides['reboot']) ? 0 : null);
        $this->state['boot_time'] = $boot;

        if ($previous !== null && abs($boot - $previous) > 120) {
            $this->alerts->send(Alert::make('server.reboot', Severity::Warning, ($this->simulation ? '[SIMULATION] ' : '').'Server restarted', $this->source())
                ->field('Server', config('monitoring.server.hostname'))
                ->field('Up since', $this->alerts->time(CarbonImmutable::createFromTimestamp($boot)))
                ->field('Note', 'The monitor service is running again.'));
        }
    }

    /** @param list<array<string, mixed>> $results */
    private function dailySummary(array $results): void
    {
        $hour = config('monitoring.server.daily_summary_hour');
        if ($hour === null || $hour === '') {
            return;
        }
        $now = CarbonImmutable::now(config('monitoring.timezone'));
        if ($now->hour !== (int) $hour || ($this->state['summary_date'] ?? null) === $now->toDateString()) {
            return;
        }
        $this->state['summary_date'] = $now->toDateString();

        $lines = [];
        foreach ($results as $r) {
            $icon = match ($r['level']) {
                'critical' => '🔴', 'warning' => '🟡', 'ok' => '🟢', default => '⚪'
            };
            $lines[] = $icon.' '.$r['label'].': '.$r['value'];
        }
        $uptime = $this->probe->uptimeSeconds();

        $this->alerts->send(Alert::make('server.daily_summary', Severity::Info, 'Daily server status', $this->source())
            ->field('Server', config('monitoring.server.hostname'))
            ->field('Uptime', $uptime ? $this->duration((int) $uptime) : null)
            ->field('Checks', "\n".implode("\n", $lines))
            ->field('Alerts waiting in spool', $this->spool->count() ?: null));
    }

    /* ───────── Helpers ───────── */

    private function source(): string
    {
        return $this->simulation ? 'monitor (simulation)' : 'server monitor';
    }

    public function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);

        return trim(($d ? $d.' d ' : '').($h ? $h.' h ' : '').($d ? '' : $m.' min'));
    }

    /** @return array<string, mixed> */
    private function load(string $path): array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : ['checks' => []];
    }

    private function save(string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        // Write then rename, so a crash never leaves half a file.
        $tmp = $path.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, json_encode($this->state, JSON_PRETTY_PRINT)) !== false) {
            @rename($tmp, $path);
        }
    }
}
