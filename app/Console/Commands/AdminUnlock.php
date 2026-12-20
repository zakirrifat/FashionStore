<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Way back in when every admin is locked out of the panel. */
class AdminUnlock extends Command
{
    protected $signature = 'admin:unlock {email? : Email of the team account to unlock} {--all : Unlock every locked team account}';

    protected $description = 'Unlock team accounts that were locked after too many failed sign-in attempts';

    public function handle(): int
    {
        $email = $this->argument('email');

        if (! $this->option('all') && blank($email)) {
            $this->error('Give an email address, or --all.');

            return self::FAILURE;
        }

        $users = User::team()->whereNotNull('locked_at')
            ->when(! $this->option('all'), fn ($q) => $q->where('email', Str::lower(trim((string) $email))))
            ->get();

        if ($users->isEmpty()) {
            $this->info($this->option('all') ? 'No team accounts are locked.' : 'No locked team account with that email.');

            return self::SUCCESS;
        }

        foreach ($users as $user) {
            $user->unlock('the admin:unlock command');
            $this->info("Unlocked {$user->email}");
        }

        return self::SUCCESS;
    }
}
