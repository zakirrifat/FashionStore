<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ShoppingCart;
use App\Support\Wishlist;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('shop.auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $credentials['email'] = Str::lower($credentials['email']);

        // Max 5 attempts per minute for each email + IP.
        $throttleKey = Str::lower($credentials['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many sign-in attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        // Team accounts sign in on the admin page, which asks for the authenticator code.
        // Signing in here would skip that code, so a correct password is sent there instead.
        // (One password check on every path, so timing doesn't show which emails are staff.)
        $provider = Auth::getProvider();
        $user = $provider->retrieveByCredentials($credentials);
        // Wrong passwords here count toward the team-account lockout too; a locked account gets the
        // same error as a wrong password (no hint that it is a team account) and is not sent on.
        if ($user instanceof User && $user->isStaff()) {
            $validPassword = $provider->validateCredentials($user, $credentials);

            if ($validPassword && ! $user->isLocked()) {
                RateLimiter::clear($throttleKey);
                Notification::make()
                    ->title('Team accounts sign in here')
                    ->body('Please sign in on this page with your password and authenticator code.')
                    ->info()
                    ->send();

                return redirect()->route('filament.admin.auth.login');
            }

            if (! $validPassword) {
                $user->recordFailedLogin('password');
            }
            event(new Failed(Auth::getDefaultDriver(), $user, $credentials));
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['email' => 'The email or password is incorrect.']);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['email' => 'The email or password is incorrect.']);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        Wishlist::mergeGuestInto($request->user());
        ShoppingCart::mergeGuestCartInto($request->user());

        return redirect()->intended(route('account.overview'));
    }

    public function showRegister(): View
    {
        return view('shop.auth.register');
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'marketing_opt_in' => ['nullable', 'boolean'],
            'terms' => ['accepted'],
        ], [
            'terms.accepted' => 'Please accept the terms and privacy policy.',
        ]);

        // Build the record explicitly so customers can never set their own role.
        $user = User::create([
            'name' => $data['name'],
            'email' => Str::lower($data['email']),
            'password' => $data['password'],
            'marketing_opt_in' => $request->boolean('marketing_opt_in'),
            'role' => 'customer',
        ]);

        event(new Registered($user));
        Auth::login($user);
        $request->session()->regenerate();
        Wishlist::mergeGuestInto($user);
        ShoppingCart::mergeGuestCartInto($user);

        return redirect()->intended(route('account.overview'))->with('status', 'Welcome! Your account has been created.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('shop.home');
    }
}
