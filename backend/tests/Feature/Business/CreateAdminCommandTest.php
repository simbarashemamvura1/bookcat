<?php

namespace Tests\Feature\Business;

use App\Models\BusinessAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    /** RefreshDatabase wipes whatever database is configured. Refuse to touch anything but the test one. */
    protected function beforeRefreshingDatabase(): void
    {
        $name = DB::connection()->getDatabaseName();

        if ($name !== 'bookcat_test') {
            throw new RuntimeException("Refusing to run: tests point at '{$name}', not 'bookcat_test'.");
        }
    }

    public function test_creates_an_active_super_admin_who_can_open_the_console(): void
    {
        $this->artisan('bookcat:create-admin', ['email' => 'Boss@Example.test', '--name' => 'The Boss'])
            ->expectsQuestion('Password (at least 12 characters)', 'a-long-enough-pass')
            ->expectsQuestion('Confirm password', 'a-long-enough-pass')
            ->assertSuccessful();

        $account = BusinessAccount::where('email', 'boss@example.test')->firstOrFail();

        $this->assertSame(BusinessAccount::ROLE_SUPER_ADMIN, $account->role);
        $this->assertSame('active', $account->status);
        $this->assertTrue($account->isSuperAdmin());
        $this->assertTrue(Hash::check('a-long-enough-pass', $account->password));
        $this->assertNotSame('a-long-enough-pass', $account->password);
    }

    public function test_refuses_a_short_password(): void
    {
        $this->artisan('bookcat:create-admin', ['email' => 'short@example.test', '--name' => 'Short'])
            ->expectsQuestion('Password (at least 12 characters)', 'tooshort')
            ->assertFailed();

        $this->assertFalse(BusinessAccount::where('email', 'short@example.test')->exists());
    }

    public function test_refuses_when_the_two_passwords_differ(): void
    {
        $this->artisan('bookcat:create-admin', ['email' => 'diff@example.test', '--name' => 'Diff'])
            ->expectsQuestion('Password (at least 12 characters)', 'a-long-enough-pass')
            ->expectsQuestion('Confirm password', 'a-different-pass!')
            ->assertFailed();

        $this->assertFalse(BusinessAccount::where('email', 'diff@example.test')->exists());
    }

    public function test_never_touches_an_account_that_already_exists(): void
    {
        $existing = new BusinessAccount(['name' => 'Old', 'email' => 'old@example.test', 'password' => 'original-password-1']);
        $existing->forceFill(['role' => BusinessAccount::ROLE_ADMIN, 'status' => 'active'])->save();

        $this->artisan('bookcat:create-admin', ['email' => 'old@example.test', '--name' => 'New'])
            ->assertFailed();

        $existing->refresh();
        $this->assertSame(BusinessAccount::ROLE_ADMIN, $existing->role);
        $this->assertSame('Old', $existing->name);
        $this->assertTrue(Hash::check('original-password-1', $existing->password));
    }

    public function test_refuses_something_that_is_not_an_email(): void
    {
        $this->artisan('bookcat:create-admin', ['email' => 'not-an-email', '--name' => 'X'])->assertFailed();
    }

    public function test_password_can_come_from_config_for_servers_that_cannot_prompt(): void
    {
        config(['bookcat_admin.bootstrap_password' => 'one-time-pass-123']);

        $this->artisan('bookcat:create-admin', [
            'email' => 'live@example.test',
            '--name' => 'Live Admin',
            '--password-from-config' => true,
        ])->assertSuccessful();

        $account = BusinessAccount::where('email', 'live@example.test')->firstOrFail();

        $this->assertTrue($account->isSuperAdmin());
        $this->assertSame('active', $account->status);
        $this->assertTrue(Hash::check('one-time-pass-123', $account->password));
    }

    public function test_config_mode_refuses_when_no_password_is_set(): void
    {
        config(['bookcat_admin.bootstrap_password' => null]);

        $this->artisan('bookcat:create-admin', [
            'email' => 'nopass@example.test',
            '--name' => 'No Pass',
            '--password-from-config' => true,
        ])->assertFailed();

        $this->assertFalse(BusinessAccount::where('email', 'nopass@example.test')->exists());
    }

    public function test_config_mode_refuses_a_short_password(): void
    {
        config(['bookcat_admin.bootstrap_password' => 'short']);

        $this->artisan('bookcat:create-admin', [
            'email' => 'weak@example.test',
            '--name' => 'Weak',
            '--password-from-config' => true,
        ])->assertFailed();

        $this->assertFalse(BusinessAccount::where('email', 'weak@example.test')->exists());
    }

    public function test_config_mode_needs_a_name_because_it_cannot_ask(): void
    {
        config(['bookcat_admin.bootstrap_password' => 'one-time-pass-123']);

        $this->artisan('bookcat:create-admin', [
            'email' => 'noname@example.test',
            '--password-from-config' => true,
        ])->assertFailed();

        $this->assertFalse(BusinessAccount::where('email', 'noname@example.test')->exists());
    }
}
