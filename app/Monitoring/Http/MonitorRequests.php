<?php

namespace App\Monitoring\Http;

use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\Listeners\ErrorAlerts;
use App\Monitoring\RequestContext;
use App\Monitoring\Severity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Watches every response, after it has been sent to the visitor (terminate):
 * 5xx answers and error rate, 403s (unauthorized access), and slow responses.
 * Adds no work before the response.
 */
class MonitorRequests
{
    private const DURATION = 'monitoring.duration_ms';

    public function __construct(private AlertManager $alerts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
        $response = $next($request);
        // Measured here, not in terminate(): terminate also counts the work done after the response.
        $request->attributes->set(self::DURATION, (microtime(true) - $started) * 1000);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            if (! $this->alerts->enabled()) {
                return;
            }
            $status = $response->getStatusCode();

            if ($status >= 500 && ! app()->isDownForMaintenance()) {
                $this->serverError($request, $status);
            }
            if ($status === 403) {
                $this->forbidden($request);
            }
            $this->slow($request, $status);
        } catch (\Throwable) {
            // Never affects the request.
        }
    }

    private function serverError(Request $request, int $status): void
    {
        $window = max(60, (int) config('monitoring.app.error_rate_window', 300));
        $key = 'mon:5xx:'.intdiv(time(), $window);
        $this->alerts->cache()->add($key, 0, $window * 2);
        $count = (int) $this->alerts->cache()->increment($key);

        if ($count >= (int) config('monitoring.app.error_rate_threshold', 10)) {
            $this->alerts->send(Alert::make('app.error_rate', Severity::Critical, 'High server error rate', RequestContext::source())
                ->field('Errors', $count.' responses with HTTP 5xx in the last '.intdiv($window, 60).' min')
                ->field('Latest endpoint', RequestContext::endpoint($request))
                ->dedupe('rate', $window), now: true);
        }

        // Exceptions were already reported by the handler; this catches 5xx answers without one.
        if (! $request->attributes->get(ErrorAlerts::REPORTED)) {
            $this->alerts->send(Alert::make('app.exception', Severity::Warning, 'HTTP '.$status.' response', RequestContext::source())
                ->field('Endpoint', RequestContext::endpoint($request))
                ->field('Category', 'server error without exception')
                ->dedupe($status.' '.RequestContext::endpoint($request)), now: true);
        }
    }

    private function forbidden(Request $request): void
    {
        $ip = (string) $request->ip();
        $alert = fn (string $title) => Alert::make('security.unauthorized', Severity::Warning, $title, RequestContext::source())
            ->field('Endpoint', RequestContext::endpoint($request))
            ->field('Signed in as', $request->user() ? '#'.$request->user()->id.' ('.$request->user()->role.')' : 'guest')
            ->field('IP', $ip)
            ->field('Device', RequestContext::device());

        if (RequestContext::isAdminArea()) {
            $this->alerts->send($alert('Access to the admin panel refused')->dedupe('admin:'.$ip, 3600), now: true);

            return;
        }

        $window = max(60, (int) config('monitoring.security.failed_login_window', 600));
        $key = 'mon:403:'.sha1($ip);
        $this->alerts->cache()->add($key, 0, $window);
        $count = (int) $this->alerts->cache()->increment($key);
        if ($count >= (int) config('monitoring.security.unauthorized_threshold', 10)) {
            $this->alerts->send($alert('Repeated unauthorized access attempts')
                ->field('Refused requests', $count.' in the last '.intdiv($window, 60).' min')
                ->dedupe('ip:'.$ip, $window), now: true);
        }
    }

    private function slow(Request $request, int $status): void
    {
        $ms = (float) $request->attributes->get(self::DURATION, 0);
        $limit = (int) config('monitoring.app.slow_response_ms', 3000);
        if ($limit <= 0 || $ms < $limit || $status >= 500 || $request->is(...(array) config('monitoring.app.slow_ignore', []))) {
            return;
        }

        $this->alerts->send(Alert::make('app.slow_response', Severity::Warning, 'Unusually slow response', RequestContext::source())
            ->field('Endpoint', RequestContext::endpoint($request))
            ->field('Response time', number_format($ms).' ms (limit '.number_format($limit).' ms)')
            ->field('Status', $status)
            ->dedupe(RequestContext::endpoint($request), 1800), now: true);
    }
}
