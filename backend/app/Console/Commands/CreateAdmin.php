<?php

namespace App\Console\Commands;

use App\Models\BusinessAccount;
use Illuminate\Console\Command;

/**
 * Creates the first super admin on a fresh server.
 *
 * On a computer the password is typed at a hidden prompt, so it never shows up in the command line,
 * the shell history or the logs. On a server that cannot prompt (Laravel Cloud's Commands tab),
 * --password-from-config reads a one-time value from the BOOKCAT_ADMIN_PASSWORD setting instead.
 */
class CreateAdmin extends Command
{
    protected $signature = 'bookcat:create-admin
        {email : The login email}
        {--name= : The display name}
        {--password-from-config : Read the password from BOOKCAT_ADMIN_PASSWORD instead of asking (for servers that cannot prompt)}';

    protected $description = 'Create a super admin account for the business console';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $fromConfig = (bool) $this->option('password-from-config');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That does not look like an email address.');

            return self::FAILURE;
        }

        if (BusinessAccount::where('email', $email)->exists()) {
            $this->error('An account with that email already exists. Nothing was changed.');

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));

        if ($name === '' && ! $fromConfig) {
            $name = trim((string) $this->ask('Name'));
        }

        if ($name === '') {
            $this->error('A name is required. Pass it with --name="Your Name".');

            return self::FAILURE;
        }

        if ($fromConfig) {
            $password = (string) config('bookcat_admin.bootstrap_password');

            if (strlen($password) < 12) {
                $this->error('BOOKCAT_ADMIN_PASSWORD is not set, or is shorter than 12 characters. Set it, redeploy, then run this again.');

                return self::FAILURE;
            }
        } else {
            $password = (string) $this->secret('Password (at least 12 characters)');

            if (strlen($password) < 12) {
                $this->error('The password must be at least 12 characters.');

                return self::FAILURE;
            }

            if ($password !== (string) $this->secret('Confirm password')) {
                $this->error('The two passwords do not match.');

                return self::FAILURE;
            }
        }

        // Role and status are not mass-assignable on purpose, so they are set here, explicitly.
        $account = new BusinessAccount(['name' => $name, 'email' => $email, 'password' => $password]);
        $account->forceFill(['role' => BusinessAccount::ROLE_SUPER_ADMIN, 'status' => 'active'])->save();

        $this->info("Super admin created: {$email}");

        if ($fromConfig) {
            $this->warn('Now DELETE the BOOKCAT_ADMIN_PASSWORD variable and redeploy, so the password is not left on the server.');
        }

        return self::SUCCESS;
    }
}
