<?php

use App\Http\Middleware\EnsureCheckoutEnabled;
use App\Http\Middleware\SecurityHeaders;
use App\Monitoring\Http\MonitorRequests;
use App\Monitoring\Listeners\ErrorAlerts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Signed-in customers who open /login or /register go to their account.
        $middleware->redirectUsersTo(fn () => route('account.overview'));
        $middleware->redirectGuestsTo(fn () => route('login'));

        $middleware->alias(['checkout' => EnsureCheckoutEnabled::class]);

        $middleware->web(append: [SecurityHeaders::class]);

        // Telegram alerts for 5xx, 403 and slow responses; works after the response is sent.
        $middleware->append(MonitorRequests::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Telegram alert for server errors (the normal log entry is still written).
        $exceptions->report(function (Throwable $e) {
            app(ErrorAlerts::class)->report($e);
        });
    })->create();
