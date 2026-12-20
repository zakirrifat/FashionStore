<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('role')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => User::ROLES[$state] ?? $state)
                    ->color(fn (string $state) => $state === 'admin' ? 'danger' : 'warning'),
                IconColumn::make('two_step')->label('Two-step sign-in')->boolean()
                    ->state(fn (User $r) => filled($r->app_authentication_secret)),
                TextColumn::make('locked_at')->label('Status')->badge()
                    ->state(fn (User $r) => $r->isLocked() ? 'Locked' : 'Active')
                    ->color(fn (string $state) => $state === 'Locked' ? 'danger' : 'success')
                    ->tooltip(fn (User $r) => $r->isLocked()
                        ? 'Locked '.$r->locked_at->diffForHumans().' after failed '.($r->locked_reason === '2fa' ? 'authenticator codes' : 'passwords')
                        : null),
                TextColumn::make('created_at')->label('Added')->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('role')->options(['staff' => 'Staff', 'admin' => 'Admin']),
                Filter::make('locked')->label('Locked accounts only')->toggle()
                    ->query(fn (Builder $query) => $query->whereNotNull('locked_at')),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('unlock')
                    ->label('Unlock')
                    ->icon('heroicon-o-lock-open')
                    ->color('success')
                    ->visible(fn (User $r) => $r->isLocked()
                        && $r->id !== auth()->id()
                        && auth()->user() instanceof User && auth()->user()->isAdmin() && ! auth()->user()->isLocked())
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $r) => 'Unlock '.$r->name.'?')
                    ->modalDescription('They were locked out after too many failed sign-in attempts. Make sure it was really them (not someone guessing their password) before unlocking.')
                    ->action(function (User $r) {
                        $r->unlock(auth()->user()->name.' (#'.auth()->id().')');
                        Notification::make()->success()->title('Account unlocked')->send();
                    }),
                Action::make('reset2fa')
                    ->label('Reset two-step')
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->visible(fn (User $r) => filled($r->app_authentication_secret) && $r->id !== auth()->id())
                    ->requiresConfirmation()
                    ->modalDescription('Use this if they lost their phone and recovery codes. They will set up two-step sign-in again next time they sign in.')
                    ->action(function (User $r) {
                        $r->saveAppAuthenticationSecret(null);
                        $r->saveAppAuthenticationRecoveryCodes(null);
                        activity('auth')->performedOn($r)->event('2fa_reset')->log('Two-step sign-in reset by admin');
                        Notification::make()->success()->title('Two-step sign-in reset')->send();
                    }),
                DeleteAction::make()
                    ->visible(fn (User $r) => $r->id !== auth()->id())
                    ->modalDescription('Removes their admin access and account.'),
            ]);
    }
}
