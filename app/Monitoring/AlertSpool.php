<?php

namespace App\Monitoring;

/**
 * Alerts that could not be delivered yet, one JSON file each.
 * Files, not the database: an alert about the database being down must survive too.
 */
class AlertSpool
{
    public function path(): string
    {
        return (string) config('monitoring.spool_path');
    }

    public function push(Alert $alert, string $reason): void
    {
        $dir = $this->path();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            return;
        }

        $file = $dir.'/'.sprintf('%.6f', microtime(true)).'-'.bin2hex(random_bytes(4)).'.json';
        @file_put_contents($file, json_encode(['queued_at' => time(), 'reason' => $reason, 'alert' => $alert->toArray()]), LOCK_EX);
    }

    /** @return list<string> oldest first */
    public function files(int $limit = 50): array
    {
        $files = glob($this->path().'/*.json') ?: [];
        sort($files);

        return array_slice($files, 0, $limit);
    }

    public function count(): int
    {
        return count(glob($this->path().'/*.json') ?: []);
    }

    /** @return array{queued_at: int, alert: Alert}|null */
    public function read(string $file): ?array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (! is_array($data) || ! isset($data['alert']['type'])) {
            return null;
        }

        try {
            return ['queued_at' => (int) ($data['queued_at'] ?? 0), 'alert' => Alert::fromArray($data['alert'])];
        } catch (\Throwable) {
            return null;
        }
    }

    public function remove(string $file): void
    {
        @unlink($file);
    }
}
