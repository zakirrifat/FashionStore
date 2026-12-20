<?php

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Admin sign-in with account lockout.
 *
 * - Every wrong password and every wrong authenticator / recovery code on a team account counts
 *   (User::recordFailedLogin); at config('app.admin_lockout_attempts') the account is locked.
 * - A locked account is told so only after the correct password, so the message never confirms an
 *   email to someone guessing; a wrong password gets the usual error.
 * - The lock is checked again on the authenticator step, so a code typed after the account was
 *   locked cannot complete the sign-in.
 * - A full sign-in clears earlier failures.
 */
class Login extends BaseLogin
{
    /** Set when the account being signed in to turned out to be locked (this request only). */
    private bool $lockedAccount = false;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $submittingCode = $this->isSubmittingMultiFactorChallenge();
        $codeUser = $submittingCode ? $this->getUserUndertakingMultiFactorAuthentication() : null;
        $this->lockedAccount = false; // the lookup above may have set it; the checks below decide

        try {
            $response = parent::authenticate();
        } catch (AccountLockedException) {
            return $this->refuseLockedAccount();
        } catch (ValidationException $exception) {
            if ($codeUser instanceof User && $this->isWrongCode($exception)) {
                if ($codeUser->recordFailedLogin('2fa')) {
                    return $this->refuseLockedAccount();
                }
            }

            throw $exception;
        }

        if ($response !== null && ($user = Filament::auth()->user()) instanceof User) {
            $user->clearFailedLogins();
        }

        return $response;
    }

    /**
     * Also called while a sign-in is in progress (after the password and on the authenticator step).
     * A locked account is refused without reporting another failed sign-in.
     */
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if ($user instanceof User && $user->isLocked()) {
            $this->lockedAccount = true;

            return false;
        }

        return parent::isUserAllowedToAccessPanel($user);
    }

    /** @param  array<string, mixed>  $credentials */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        if ($this->lockedAccount) {
            return; // right password on a locked account: not another failure
        }

        if ($user instanceof User && $user->isStaff()) {
            $user->recordFailedLogin('password');
        }

        parent::fireFailedEvent($guard, $user, $credentials);
    }

    protected function throwFailureValidationException(): never
    {
        if ($this->lockedAccount) {
            throw new AccountLockedException;
        }

        parent::throwFailureValidationException();
    }

    /** An entered (not empty) authenticator or recovery code was rejected. */
    private function isWrongCode(ValidationException $exception): bool
    {
        $codes = Arr::dot((array) ($this->data['multiFactor'] ?? []));

        foreach (array_keys($exception->errors()) as $field) {
            if (! str_starts_with($field, 'data.multiFactor.')) {
                continue;
            }
            $value = $codes[substr($field, strlen('data.multiFactor.'))] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function refuseLockedAccount(): null
    {
        // Back to the email/password form; the authenticator step cannot be resumed.
        $this->userUndertakingMultiFactorAuthentication = null;
        $this->data['multiFactor'] = [];
        $this->data['password'] = null;

        Notification::make()
            ->title('Account locked')
            ->body('This account was locked after too many failed sign-in attempts. Ask an administrator to unlock it.')
            ->danger()
            ->persistent()
            ->send();

        $this->addError('data.email', 'This account is locked. Ask an administrator to unlock it.');

        return null;
    }
}
