<?php

namespace App\Console\Commands;

use App\Monitoring\AlertManager;
use App\Monitoring\Server\HealthMonitor;
use Illuminate\Console\Command;

/**
 * The server monitor. systemd runs it as a service (deploy/systemd/fashionstore-monitor.service);
 * --once runs a single pass for testing.
 */
class MonitorRun extends Command
{
    protected $signature = 'monitor:run
        {--once : Run one pass and exit}
        {--simulate= : Fake readings, e.g. "cpu=95,ram=92,disk=85,load=5,website=down,database=down,network=down,ssl=5,reboot" (implies --once; separate state file)}
        {--reset-simulation : Forget the simulation state, then exit}';

    protected $description = 'Monitor server health and send Telegram alerts';

    public function handle(HealthMonitor $monitor, AlertManager $alerts): int
    {
        $simState = dirname((string) config('monitoring.server.state_path')).'/state-simulation.json';

        if ($this->option('reset-simulation')) {
            @unlink($simState);
            $this->info('Simulation state cleared.');

            return self::SUCCESS;
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->warn('Running as root: files it creates may not be writable by the website. Prefer: sudo -u www-data php artisan monitor:run …');
        }
        if (! $alerts->enabled()) {
            $this->warn('Telegram is not configured or MONITORING_ENABLED=false: checks run, but no alerts are sent.');
        }

        $overrides = $this->parseSimulation((string) $this->option('simulate'));
        if ($overrides !== []) {
            $this->table(['Check', 'Level', 'Value'], $this->rows($monitor->run($overrides, $simState)));
            $this->info('Simulation done (state: '.$simState.'). Run again with healthy values to test recovery, e.g. --simulate="cpu=10".');

            return self::SUCCESS;
        }

        if ($this->option('once')) {
            $this->table(['Check', 'Level', 'Value'], $this->rows($monitor->run()));
            $sent = $alerts->flushSpool();
            $this->line('Spooled alerts delivered: '.$sent);

            return self::SUCCESS;
        }

        $interval = max(10, (int) config('monitoring.server.interval', 60));
        $stopAt = time() + max(300, (int) config('monitoring.server.max_runtime', 86400));
        $this->info('Monitoring every '.$interval.' s.');

        while (time() < $stopAt) {
            $started = microtime(true);
            try {
                $monitor->run();
                $alerts->flushSpool();
            } catch (\Throwable $e) {
                // One bad pass must not stop the service; the error goes to laravel.log.
                report($e);
            }
            gc_collect_cycles();
            sleep(max(1, (int) ceil($interval - (microtime(true) - $started))));
        }

        // A clean restart once a day keeps memory flat; systemd starts it again.
        return self::SUCCESS;
    }

    /** @return array<string, string> */
    private function parseSimulation(string $spec): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $spec))) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '1');
            $out[strtolower(trim($key))] = strtolower(trim($value));
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $results */
    private function rows(array $results): array
    {
        return array_map(fn ($r) => [$r['label'], $r['level'] ?? 'n/a', $r['value']], $results);
    }
}
