<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs staff out of the admin panel after config('app.admin_idle_timeout') minutes without activity.
 *
 * Runs on admin pages and (as Livewire persistent middleware) on their Livewire requests. Background
 * polling (the notification bell, table and chart refreshes) does not count as activity, but an open
 * tab is still sent to the sign-in page by the first poll after the time runs out.
 *
 * "Keep me signed in" would sign an expired admin straight back in, so a session that was restored
 * from the remember cookie has to sign in with the password before it can use the panel.
 */
class AdminIdleTimeout
{
    public const LAST_ACTIVE = 'admin.last_active_at';

    public const VIA_REMEMBER = 'auth.via_remember';

    /** Livewire calls that poll on a timer rather than come from a click. */
    private const POLL_CALLS = ['$refresh', 'updateChartData'];

    public function handle(Request $request, Closure $next): Response
    {
        $minutes = (int) config('app.admin_idle_timeout');
        $session = $request->session();

        if ($minutes <= 0 || ! Auth::check()) {
            return $next($request);
        }

        $last = $session->get(self::LAST_ACTIVE);
        $expired = $last === null
            ? (bool) $session->get(self::VIA_REMEMBER)
            : now()->timestamp - (int) $last > $minutes * 60;

        if ($expired) {
            Auth::guard()->logout();
            $session->invalidate();
            $session->regenerateToken();

            Notification::make()
                ->title('You were signed out')
                ->body("Admin sessions end after {$minutes} minutes without activity. Please sign in again.")
                ->warning()
                ->persistent()
                ->send();

            // On a Livewire request Livewire turns this redirect into a full-page visit.
            return redirect()->route('filament.admin.auth.login');
        }

        if ($last === null || ! $this->isBackgroundPoll($request)) {
            $session->put(self::LAST_ACTIVE, now()->timestamp);
        }

        return $next($request);
    }

    /** A Livewire request that only refreshes components: no field changes and no calls besides polling. */
    private function isBackgroundPoll(Request $request): bool
    {
        if (! $request->hasHeader('X-Livewire')) {
            return false;
        }

        foreach ((array) $request->input('components', []) as $component) {
            if (! empty($component['updates'])) {
                return false;
            }
            foreach ($component['calls'] ?? [] as $call) {
                if (! in_array($call['method'] ?? null, self::POLL_CALLS, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
