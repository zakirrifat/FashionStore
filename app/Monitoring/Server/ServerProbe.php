<?php

namespace App\Monitoring\Server;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Reads server facts cheaply: /proc files and PHP built-ins, no shell commands.
 * Every method returns null when the fact is not available (e.g. on a Windows dev PC).
 */
class ServerProbe
{
    /** @return array{busy: int, total: int}|null */
    public function cpuTimes(): ?array
    {
        $line = @file('/proc/stat', FILE_IGNORE_NEW_LINES)[0] ?? null;
        if (! $line || ! str_starts_with($line, 'cpu ')) {
            return null;
        }
        $v = array_map('intval', preg_split('/\s+/', trim(substr($line, 4))));
        $total = array_sum(array_slice($v, 0, 8)); // user nice system idle iowait irq softirq steal
        $idle = ($v[3] ?? 0) + ($v[4] ?? 0);

        return ['busy' => $total - $idle, 'total' => $total];
    }

    /** CPU % between two cpuTimes() samples. */
    public function cpuPercent(?array $before, ?array $after): ?float
    {
        if (! $before || ! $after || $after['total'] <= $before['total']) {
            return null;
        }

        return round(100 * ($after['busy'] - $before['busy']) / ($after['total'] - $before['total']), 1);
    }

    /** @return array{percent: float, used_mb: int, total_mb: int, swap_percent: ?float}|null */
    public function memory(): ?array
    {
        $raw = @file_get_contents('/proc/meminfo');
        if (! $raw || ! preg_match_all('/^(\w+):\s+(\d+)/m', $raw, $m)) {
            return null;
        }
        $info = array_combine($m[1], array_map('intval', $m[2]));
        $total = $info['MemTotal'] ?? 0;
        if ($total <= 0 || ! isset($info['MemAvailable'])) {
            return null;
        }
        $used = $total - $info['MemAvailable'];
        $swapTotal = $info['SwapTotal'] ?? 0;

        return [
            'percent' => round(100 * $used / $total, 1),
            'used_mb' => intdiv($used, 1024),
            'total_mb' => intdiv($total, 1024),
            'swap_percent' => $swapTotal > 0 ? round(100 * ($swapTotal - ($info['SwapFree'] ?? 0)) / $swapTotal, 1) : null,
        ];
    }

    /** @return array{percent: float, used_gb: float, total_gb: float}|null */
    public function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (! $total || $free === false) {
            return null;
        }

        return [
            'percent' => round(100 * ($total - $free) / $total, 1),
            'used_gb' => round(($total - $free) / 1073741824, 1),
            'total_gb' => round($total / 1073741824, 1),
        ];
    }

    /** @return array{1: float, 5: float, 15: float, cores: int}|null */
    public function load(): ?array
    {
        $raw = @file_get_contents('/proc/loadavg');
        if (! $raw) {
            return null;
        }
        [$one, $five, $fifteen] = array_map('floatval', explode(' ', $raw));
        $cores = preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo')) ?: 1;

        return [1 => $one, 5 => $five, 15 => $fifteen, 'cores' => $cores];
    }

    public function uptimeSeconds(): ?float
    {
        $raw = @file_get_contents('/proc/uptime');

        return $raw ? (float) explode(' ', $raw)[0] : null;
    }

    /** True when at least one target answers a TCP connect. */
    public function network(array $targets): ?bool
    {
        if ($targets === []) {
            return null;
        }
        foreach ($targets as $target) {
            [$host, $port] = array_pad(explode(':', $target, 2), 2, '443');
            $socket = @fsockopen($host, (int) $port, $errno, $errstr, 3);
            if ($socket) {
                fclose($socket);

                return true;
            }
        }

        return false;
    }

    /** @return array{up: bool, status: ?int, ms: int, error: ?string} */
    public function website(string $url, int $timeout): array
    {
        $start = microtime(true);
        try {
            $response = Http::timeout($timeout)->connectTimeout(min(5, $timeout))
                ->withHeaders(['User-Agent' => 'FashionStore-Monitor/1.0'])
                ->get($url);
            $ms = (int) round((microtime(true) - $start) * 1000);

            return ['up' => $response->successful(), 'status' => $response->status(), 'ms' => $ms, 'error' => $response->successful() ? null : 'HTTP '.$response->status()];
        } catch (\Throwable $e) {
            $ms = (int) round((microtime(true) - $start) * 1000);
            $error = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout after '.$timeout.' s' : 'connection failed';

            return ['up' => false, 'status' => null, 'ms' => $ms, 'error' => $error];
        }
    }

    /** @return array{days: ?int, expires: ?string, error: ?string} */
    public function ssl(string $host): array
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host,
            'verify_peer' => false, 'verify_peer_name' => false, // read the dates even of a broken cert
        ]]);
        $client = @stream_socket_client('ssl://'.$host.':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        if (! $client) {
            return ['days' => null, 'expires' => null, 'error' => 'could not connect to '.$host.':443'];
        }
        $cert = stream_context_get_params($client)['options']['ssl']['peer_certificate'] ?? null;
        fclose($client);
        $info = $cert ? openssl_x509_parse($cert) : false;
        if (! $info || empty($info['validTo_time_t'])) {
            return ['days' => null, 'expires' => null, 'error' => 'could not read the certificate'];
        }
        $expires = (int) $info['validTo_time_t'];

        return ['days' => (int) floor(($expires - time()) / 86400), 'expires' => gmdate('Y-m-d H:i', $expires).' UTC', 'error' => null];
    }

    /** @return array{up: bool, ms: int, error: ?string} */
    public function database(): array
    {
        $start = microtime(true);
        try {
            DB::purge(); // fresh connection every time: a long-running process must not trust an old one
            DB::select('select 1');

            return ['up' => true, 'ms' => (int) round((microtime(true) - $start) * 1000), 'error' => null];
        } catch (\Throwable $e) {
            return ['up' => false, 'ms' => (int) round((microtime(true) - $start) * 1000), 'error' => class_basename($e)];
        } finally {
            rescue(fn () => DB::disconnect(), null, false);
        }
    }

    /** Jobs waiting longer than $minutes in the database queue, or null if not applicable. */
    public function queueBacklog(int $minutes): ?int
    {
        if (config('queue.default') !== 'database') {
            return null;
        }
        try {
            DB::purge();
            $table = config('queue.connections.database.table', 'jobs');
            if (! Schema::hasTable($table)) {
                return null;
            }

            return DB::table($table)->whereNull('reserved_at')->where('available_at', '<', time() - $minutes * 60)->count();
        } catch (\Throwable) {
            return null; // the database check reports that problem
        } finally {
            rescue(fn () => DB::disconnect(), null, false);
        }
    }
}
