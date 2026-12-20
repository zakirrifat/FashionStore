<?php

namespace App\Models;

use App\Services\AdminNotifier;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    use LogsActivity {
        shouldLogEvent as traitShouldLogEvent;
    }

    public const ROLES = ['customer' => 'Customer', 'staff' => 'Staff', 'admin' => 'Admin'];

    /** Lockout columns (failed_login_attempts, last_failed_login_at, locked_at, locked_reason) are deliberately not fillable. */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',          // never fill from customer input (register/profile build their own arrays)
        'phone',
        'marketing_opt_in',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'marketing_opt_in' => 'boolean',
            'failed_login_attempts' => 'integer',
            'last_failed_login_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }

    /**
     * Only staff and admins may sign in to /admin; customers never can.
     * A locked account is NOT refused here: Filament checks this after the password and would report
     * another failed sign-in. The lock is enforced by App\Filament\Auth\Login, the shop login and
     * App\Http\Middleware\BlockLockedAccounts instead.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($this->role, ['staff', 'admin'], true);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isStaff(): bool
    {
        return in_array($this->role, ['staff', 'admin'], true);
    }

    public function scopeCustomers(Builder $query): Builder
    {
        return $query->where('role', 'customer');
    }

    public function scopeTeam(Builder $query): Builder
    {
        return $query->whereIn('role', ['staff', 'admin']);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class)->orderByDesc('is_default')->latest();
    }

    public function wishlistItems(): HasMany
    {
        return $this->hasMany(WishlistItem::class)->latest();
    }

    /** Activity log: record changes to staff accounts (role, email…). Never passwords or 2FA secrets. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'role'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /** Customers' own profile edits are not admin activity. */
    protected function shouldLogEvent(string $eventName): bool
    {
        if (! $this->isStaff() && ! in_array($this->getOriginal('role'), ['staff', 'admin'], true)) {
            return false;
        }

        return $this->traitShouldLogEvent($eventName);
    }

    /* ───────── Sign-in lockout (team accounts only) ───────── */

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Count a wrong password or authenticator/recovery code ($reason: password | 2fa).
     * Failures older than config('app.admin_lockout_decay_hours') start the count again; reaching
     * config('app.admin_lockout_attempts') locks the account until someone unlocks it.
     * Returns true when this failure locked the account.
     */
    public function recordFailedLogin(string $reason): bool
    {
        if (! $this->isStaff()) {
            return false;
        }

        $max = max(1, (int) config('app.admin_lockout_attempts', 5));
        $decayHours = max(1, (int) config('app.admin_lockout_decay_hours', 24));

        // Row lock so parallel attempts cannot both read the same count.
        $lockedNow = DB::transaction(function () use ($reason, $max, $decayHours): bool {
            $row = DB::table($this->getTable())->where('id', $this->getKey())->lockForUpdate()
                ->first(['failed_login_attempts', 'last_failed_login_at', 'locked_at']);

            if ($row === null || $row->locked_at !== null) {
                return false;
            }

            $stale = $row->last_failed_login_at === null
                || Carbon::parse($row->last_failed_login_at)->lt(now()->subHours($decayHours));
            $attempts = min(255, ($stale ? 0 : (int) $row->failed_login_attempts) + 1);
            $lock = $attempts >= $max;

            DB::table($this->getTable())->where('id', $this->getKey())->update([
                'failed_login_attempts' => $attempts,
                'last_failed_login_at' => now(),
            ] + ($lock ? [
                'locked_at' => now(),
                'locked_reason' => $reason,
                // Ends every "keep me signed in" cookie for this account.
                'remember_token' => Str::random(60),
            ] : []));

            return $lock;
        });

        $this->refresh();

        if ($lockedNow) {
            activity('auth')->performedOn($this)->event('admin.locked')
                ->withProperties(['reason' => $reason, 'attempts' => $this->failed_login_attempts])
                ->log('Account locked after '.$this->failed_login_attempts.' failed sign-in attempts ('.($reason === '2fa' ? 'authenticator code' : 'password').')');
            AdminNotifier::accountLocked($this);
        }

        return $lockedNow;
    }

    /** Failed sign-ins still allowed before the account locks (counts within the decay window only). */
    public function remainingLoginAttempts(): int
    {
        if ($this->isLocked()) {
            return 0;
        }

        $decayHours = max(1, (int) config('app.admin_lockout_decay_hours', 24));
        $counted = $this->last_failed_login_at?->gte(now()->subHours($decayHours)) ? $this->failed_login_attempts : 0;

        return max(0, max(1, (int) config('app.admin_lockout_attempts', 5)) - $counted);
    }

    /** After a successful admin sign-in: forget earlier failures. */
    public function clearFailedLogins(): void
    {
        if ($this->failed_login_attempts === 0 && $this->last_failed_login_at === null && ! $this->isLocked()) {
            return;
        }

        $this->forceFill([
            'failed_login_attempts' => 0,
            'last_failed_login_at' => null,
            'locked_at' => null,
            'locked_reason' => null,
        ])->saveQuietly();
    }

    /** Lift a lock (Users table action or `php artisan admin:unlock`). */
    public function unlock(?string $by = null): void
    {
        $wasLocked = $this->isLocked();
        $this->clearFailedLogins();

        if ($wasLocked) {
            activity('auth')->performedOn($this)->event('admin.unlocked')
                ->log('Account unlocked'.($by ? ' by '.$by : ''));
            AdminNotifier::resolve('locked:'.$this->id);
        }
    }
}
