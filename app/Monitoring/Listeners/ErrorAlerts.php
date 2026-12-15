<?php

namespace App\Monitoring\Listeners;

use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\RequestContext;
use App\Monitoring\Severity;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Application errors. Alerts carry the endpoint pattern, the exception class and where it was
 * thrown — never the exception message, which can hold SQL, credentials or customer data.
 * The full error stays in storage/logs/laravel.log as before.
 */
class ErrorAlerts
{
    use DetectsLostConnections;

    /** Request attribute set once the exception handler has alerted for this request. */
    public const REPORTED = 'monitoring.reported';

    /** MySQL client/server codes meaning "cannot reach or log in to the database". */
    private const DB_CONNECTION_CODES = [1040, 1044, 1045, 1049, 2002, 2003, 2005, 2006, 2013];

    public function __construct(private AlertManager $alerts) {}

    public function register(): void
    {
        Queue::failing(fn (JobFailed $event) => $this->jobFailed($event));
    }

    /** Called from the exception handler (bootstrap/app.php) for every reported exception. */
    public function report(Throwable $e): void
    {
        try {
            // Jobs are covered by Queue::failing; artisan commands are watched by whoever runs them.
            if (! RequestContext::inRequest()) {
                return;
            }
            request()->attributes->set(self::REPORTED, true);

            $location = $this->location($e);

            if ($this->isDatabaseConnectionError($e)) {
                $this->alerts->send(Alert::make('app.database', Severity::Critical, 'Database connection failure', RequestContext::source())
                    ->field('Endpoint', RequestContext::endpoint())
                    ->field('Category', 'database connection')
                    ->field('Error', class_basename($e).' (code '.$this->dbCode($e).')')
                    ->field('Server', config('monitoring.server.hostname'))
                    ->dedupe('db-connection', 600));

                return;
            }

            $api = request()->expectsJson() || request()->is('livewire/*');
            $this->alerts->send(Alert::make($api ? 'app.api' : 'app.exception', Severity::Warning, $api ? 'API request failed (HTTP 500)' : 'HTTP 500 server error', RequestContext::source())
                ->field('Endpoint', RequestContext::endpoint())
                ->field('Category', $api ? 'API / AJAX' : 'page request')
                ->field('Exception', get_class($e))
                ->field('Location', $location)
                ->field('Details', 'see storage/logs/laravel.log at this time')
                ->dedupe(get_class($e).'@'.$location));
        } catch (Throwable) {
            // Never let alerting interfere with the error page.
        }
    }

    public function jobFailed(JobFailed $event): void
    {
        try {
            $name = rescue(fn () => $event->job->resolveName(), 'unknown job', false);

            $this->alerts->send(Alert::make('app.job_failed', Severity::Warning, 'Background job failed', 'queue')
                ->field('Job', $name)
                ->field('Queue', $event->connectionName.' / '.rescue(fn () => $event->job->getQueue(), '?', false))
                ->field('Attempts', rescue(fn () => $event->job->attempts(), null, false))
                ->field('Exception', get_class($event->exception))
                ->field('Location', $this->location($event->exception))
                ->dedupe($name, 1800));
        } catch (Throwable) {
        }
    }

    public function isDatabaseConnectionError(Throwable $e): bool
    {
        for ($current = $e; $current; $current = $current->getPrevious()) {
            if (! $current instanceof \PDOException && ! $current instanceof QueryException) {
                continue;
            }
            if ($this->causedByLostConnection($current) || in_array($this->dbCode($current), self::DB_CONNECTION_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    private function dbCode(Throwable $e): int
    {
        for ($current = $e; $current; $current = $current->getPrevious()) {
            $info = $current instanceof \PDOException ? $current->errorInfo : (property_exists($current, 'errorInfo') ? $current->errorInfo : null);
            if (is_array($info) && isset($info[1]) && is_numeric($info[1])) {
                return (int) $info[1];
            }
            // "SQLSTATE[HY000] [2002] Connection refused": the driver code is in brackets.
            if (preg_match('/SQLSTATE\[\w+\] \[(\d+)\]/', $current->getMessage(), $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    private function location(Throwable $e): string
    {
        $file = str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $e->getFile());

        return $file.':'.$e->getLine();
    }
}
