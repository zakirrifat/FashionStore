<?php

namespace App\Monitoring;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Safe facts about the current request for alerts: no query strings, tokens or cookies. */
final class RequestContext
{
    /** Inside a web request (artisan and the monitor service are not; feature tests are). */
    public static function inRequest(): bool
    {
        return ! app()->runningInConsole() || app()->runningUnitTests();
    }

    /** "POST /reset-password/{token}" — the route pattern, so tokens in URLs are never sent. */
    public static function endpoint(?Request $request = null): string
    {
        $request ??= request();
        $route = $request->route();
        $path = $route && method_exists($route, 'uri') ? $route->uri() : $request->path();

        return $request->method().' /'.ltrim(Str::limit($path, 120, '…'), '/');
    }

    public static function ip(): ?string
    {
        return self::inRequest() ? request()->ip() : null;
    }

    public static function device(): ?string
    {
        if (! self::inRequest()) {
            return null;
        }
        $ua = (string) request()->userAgent();

        return $ua === '' ? null : Str::limit($ua, 120, '…');
    }

    public static function source(): string
    {
        if (! self::inRequest()) {
            return 'console';
        }

        return self::isAdminArea() ? 'admin panel' : 'website';
    }

    /**
     * The admin panel, including its sign-in form: Filament forms post to /livewire/update,
     * so for those the page they were sent from decides (only used for labels and routing alerts).
     */
    public static function isAdminArea(): bool
    {
        if (! self::inRequest()) {
            return false;
        }
        if (request()->is('admin', 'admin/*')) {
            return true;
        }
        $from = (string) parse_url((string) request()->headers->get('referer'), PHP_URL_PATH);

        return request()->is('livewire/*') && ($from === '/admin' || str_starts_with($from, '/admin/'));
    }
}
