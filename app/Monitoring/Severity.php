<?php

namespace App\Monitoring;

enum Severity: string
{
    case Info = 'INFO';
    case Warning = 'WARNING';
    case Critical = 'CRITICAL';

    public function icon(): string
    {
        return match ($this) {
            self::Info => 'ℹ️',
            self::Warning => '⚠️',
            self::Critical => '🚨',
        };
    }
}
