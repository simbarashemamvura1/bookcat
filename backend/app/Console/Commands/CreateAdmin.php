<?php

namespace App\Console\Commands;

use App\Models\BusinessAccount;
use Illuminate\Console\Command;

/**
 * Creates the first super admin on a fresh server. The password is typed at a hidden prompt,
 * so it never appears in the command line, the shell history or the logs.
 */
class CreateAdmin extends Command
{
    protected $signature = 'bookcat:create-admin {email : The login email} {--name= : The display name}';

    protected $description = 'Create a super admin account for the business console';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That does not look like an email address.');

            return self::FAILURE;
        }

        if (BusinessAccount::where('email', $email)->exists()) {
            $this->error('An account with that email already exists. Nothing was changed.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('Name')));

        if ($name === '') {
            $this->error('A name is required.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (at least 12 characters)');

        if (strlen($password) < 12) {
            $this->error('The password must be at least 12 characters.');

            return self::FAILURE;
        }

        if ($password !== (string) $this->secret('Confirm password')) {
            $this->error('The two passwords do not match.');

            return self::FAILURE;
        }

        // Role and status are not mass-assignable on purpose, so they are set here, explicitly.
        $account = new BusinessAccount(['name' => $name, 'email' => $email, 'password' => $password]);
        $account->forceFill(['role' => BusinessAccount::ROLE_SUPER_ADMIN, 'status' => 'active'])->save();

        $this->info("Super admin created: {$email}");

        return self::SUCCESS;
    }
}
