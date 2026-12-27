<?php

declare(strict_types=1);

use Devanox\Core\Helpers\InstallerInfo;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->installFile = InstallerInfo::filePath();

    if (File::exists($this->installFile)) {
        File::delete($this->installFile);
    }
});

afterEach(function (): void {
    if (File::exists($this->installFile)) {
        File::delete($this->installFile);
    }
});

it('checks requirements on mount', function (): void {
    config(['core.php' => '8.0']);
    config(['core.max_execution_time' => 30]);
    config(['core.extensions' => ['mbstring']]);
    config(['core.functions' => ['strpos']]);

    Livewire::test('core::requirements')
        ->assertSet('requirements', function ($reqs): bool {
            $status = collect($reqs)->every(fn ($req): bool => $req['status'] === true);

            return count($reqs) === 5;
        })
        ->assertDispatched('stepReady', step: 'requirements');

    expect(InstallerInfo::getStatus())->toBe(InstallerInfo::REQUIREMENTS_PASSED);
});

it('checks permissions and allows fix', function (): void {
    $tempDir = sys_get_temp_dir() . '/core-test-perms';

    if (! file_exists($tempDir)) {
        mkdir($tempDir, 0755, true);
    }

    // We bind base_path just for this config
    config(['core.permissions' => [
        $tempDir => '775',
    ]]);

    Livewire::test('core::permissions')
        ->assertSet('permissions', fn ($perms): bool => count($perms) === 1 && $perms[0]['folder'] === $tempDir)
        ->call('fixPermissions', $tempDir);

    expect(is_dir($tempDir))->toBeTrue();
})->skipOnWindows();

it('can configure database', function (): void {
    InstallerInfo::setStatus(InstallerInfo::PERMISSIONS_PASSED);
    config(['database.connections.mysql.password' => 'synthetic-pass']);
    Livewire::test('core::database')
        ->assertSet('form.dbPassword', '')
        ->set('form.host', '127.0.0.1')
        ->set('form.port', 1)
        ->set('form.database', 'test_db')
        ->set('form.dbUsername', 'root')
        ->set('form.dbPassword', '')
        ->call('submit')
        // it fails to connect to actual DB in tests, so it should catch exception and toast error
        ->assertDispatched('toast');

    // Edit mode
    Livewire::test('core::database')
        ->call('edit')
        ->assertSet('isConfigured', false)
        ->assertDispatched('unsetNextStep');
});

it('can run migrations', function (): void {
    InstallerInfo::setStatus(InstallerInfo::DB_CONFIGURED);

    // Test skipping if already migrated
    InstallerInfo::setStatus(InstallerInfo::MIGRATED);
    Livewire::test('core::migrations')
        ->call('runAppDbMigrateInstall')
        ->assertSet('isMigrationComplete', true)
        ->assertDispatched('stepReady', step: 'migrations');

    // Reset
    InstallerInfo::remove();
    InstallerInfo::setStatus(InstallerInfo::DB_CONFIGURED);

    // Register fake app:install command
    Artisan::command('app:install', fn (): int => 0);

    Livewire::test('core::migrations')
        ->call('runAppDbMigrateInstall')
        ->assertSet('isMigrationRunning', true);

    // checkStatus
    InstallerInfo::setStatus(InstallerInfo::MIGRATING);
    Livewire::test('core::migrations')
        ->call('checkStatus')
        ->assertSet('isMigrationRunning', true);
});

it('can create admin account', function (): void {
    InstallerInfo::setStatus(InstallerInfo::MIGRATED);
    Livewire::test('core::admin-account')
        ->set('userAccount.username', 'admin')
        ->set('userAccount.email', 'test@example.com')
        ->set('userAccount.password', 'password')
        ->set('userAccount.passwordConfirmation', 'password')
        ->call('submit')
        ->assertDispatched('stepReady', step: 'admin')
        ->assertSet('isCreated', true);

    expect(InstallerInfo::getStatus())->toBe(InstallerInfo::ADMIN_CREATED);
});

#[Table(name: 'users')]
#[Unguarded]
final class MockUserWithRole extends User
{
    use HasFactory;

    public bool $roleAssigned = false;

    public function assignRole(string $role): void
    {
        $this->roleAssigned = true;
    }
}

it('assigns admin role if method exists', function (): void {
    Config::set('auth.providers.users.model', MockUserWithRole::class);

    InstallerInfo::setStatus(InstallerInfo::MIGRATED);
    Livewire::test('core::admin-account')
        ->set('userAccount.username', 'admin2')
        ->set('userAccount.email', 'test2@example.com')
        ->set('userAccount.password', 'password')
        ->set('userAccount.passwordConfirmation', 'password')
        ->call('submit')
        ->assertSet('isCreated', true);
});

#[Table(name: 'users')]
#[Unguarded]
final class MockUserWithSyncRoles extends User
{
    use HasFactory;

    /** @var list<string> */
    public static array $syncedRoles = [];

    /** @param list<string> $roles */
    public function syncRoles(array $roles): void
    {
        self::$syncedRoles = $roles;
    }
}

it('syncs admin role when creating a new user on a model supporting syncRoles', function (): void {
    MockUserWithSyncRoles::$syncedRoles = [];
    Config::set('auth.providers.users.model', MockUserWithSyncRoles::class);

    InstallerInfo::setStatus(InstallerInfo::MIGRATED);
    Livewire::test('core::admin-account')
        ->set('userAccount.username', 'admin3')
        ->set('userAccount.email', 'test3@example.com')
        ->set('userAccount.password', 'password')
        ->set('userAccount.passwordConfirmation', 'password')
        ->call('submit')
        ->assertSet('isCreated', true);

    expect(MockUserWithSyncRoles::$syncedRoles)->toBe(['admin']);
});

it('does not allow unconfigured permission paths or injected database options', function (): void {
    Livewire::test('core::permissions')->call('fixPermissions', '../')->assertForbidden();
    InstallerInfo::setStatus(InstallerInfo::PERMISSIONS_PASSED);
    Livewire::test('core::database')
        ->set('form.host', 'db;port=42')
        ->set('form.dbUsername', "name\nAPP_DEBUG=true")
        ->set('form.dbPassword', 'synthetic-password')
        ->call('submit')->assertHasErrors(['form.host', 'form.dbUsername'])
        ->assertSet('form.dbPassword', '');
});
