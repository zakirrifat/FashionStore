<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a locked team account out of the admin panel on its next request (page or Livewire),
 * so locking an account also ends sessions that were already signed in.
 * "Keep me signed in" cookies stop working because locking rotates the remember token.
 */
class BlockLockedAccounts
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user instanceof User && $user->isLocked()) {
            Auth::guard()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            Notification::make()
                ->title('Account locked')
                ->body('This account was locked after too many failed sign-in attempts. Ask an administrator to unlock it.')
                ->danger()
                ->persistent()
                ->send();

            return redirect()->route('filament.admin.auth.login');
        }

        return $next($request);
    }
}
