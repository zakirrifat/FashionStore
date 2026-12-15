<?php

namespace App\Providers;

use App\Monitoring\AlertManager;
use App\Monitoring\AlertSpool;
use App\Monitoring\Listeners\ActivityAlerts;
use App\Monitoring\Listeners\ErrorAlerts;
use App\Monitoring\TelegramClient;
use Illuminate\Support\ServiceProvider;

/** Telegram alerts and monitoring: see config/monitoring.php and docs/MONITORING.md. */
class MonitoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TelegramClient::class);
        $this->app->singleton(AlertSpool::class);
        $this->app->singleton(AlertManager::class);
        $this->app->singleton(ActivityAlerts::class);
        $this->app->singleton(ErrorAlerts::class);
    }

    public function boot(): void
    {
        // Listeners are cheap; AlertManager does nothing while Telegram is not configured.
        $this->app->make(ActivityAlerts::class)->register();
        $this->app->make(ErrorAlerts::class)->register();
    }
}
