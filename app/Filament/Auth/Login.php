<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\RequestContext;
use App\Monitoring\Severity;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Support\Htmlable;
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
 * - A wrong code says how many attempts are left (the person has already proved the password,
 *   so this reveals nothing to a stranger) and sends a Telegram alert.
 * - The password form tells everyone about the limit, the same text for every email.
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
            $wrongFields = $codeUser instanceof User ? $this->wrongCodeFields($exception) : [];

            if ($wrongFields !== []) {
                if ($codeUser->recordFailedLogin('2fa')) {
                    return $this->refuseLockedAccount(); // the lock alert covers this one
                }

                $this->alertWrongCode($codeUser);

                throw $this->withAttemptsLeft($exception, $wrongFields, $codeUser->remainingLoginAttempts());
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

    /** Same text for every email, so it reveals nothing about which accounts exist. */
    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        $max = max(1, (int) config('app.admin_lockout_attempts', 5));

        return "Team accounts are locked after {$max} failed sign-in attempts.";
    }

    /**
     * Fields whose entered (not empty) authenticator or recovery code was rejected.
     *
     * @return list<string>
     */
    private function wrongCodeFields(ValidationException $exception): array
    {
        $codes = Arr::dot((array) ($this->data['multiFactor'] ?? []));
        $fields = [];

        foreach (array_keys($exception->errors()) as $field) {
            if (! str_starts_with($field, 'data.multiFactor.')) {
                continue;
            }
            $value = $codes[substr($field, strlen('data.multiFactor.'))] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** @param  list<string>  $fields */
    private function withAttemptsLeft(ValidationException $exception, array $fields, int $left): ValidationException
    {
        $note = $left === 1
            ? '1 attempt left before this account is locked.'
            : "{$left} attempts left before this account is locked.";

        $messages = $exception->errors();
        foreach ($fields as $field) {
            $messages[$field] = [rtrim((string) ($messages[$field][0] ?? 'The code is invalid.')).' '.$note];
        }

        return ValidationException::withMessages($messages);
    }

    /** Wrong code after the right password: the password may be known to someone else. */
    private function alertWrongCode(User $user): void
    {
        app(AlertManager::class)->send(
            Alert::make('security.admin_2fa_failed', Severity::Warning, 'Wrong authenticator code after a correct admin password', 'admin panel')
                ->field('Account', $user->name.' (#'.$user->id.', '.$user->role.')')
                ->field('Email', $user->email)
                ->field('Failed attempts', $user->failed_login_attempts.' (locks at '.max(1, (int) config('app.admin_lockout_attempts', 5)).')')
                ->field('Note', 'The password was right. If this was not them, change their password.')
                ->field('IP', RequestContext::ip())
                ->field('Device', RequestContext::device())
                ->dedupe($user->id.':'.RequestContext::ip(), 600)
        );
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
