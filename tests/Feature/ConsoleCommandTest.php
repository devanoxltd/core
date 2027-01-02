<?php

declare(strict_types=1);

use Devanox\Core\Console\Commands\MigrateCheck;
use Devanox\Core\Helpers\App;
use Devanox\Core\Models\License;
use Devanox\Core\Models\Tenant;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Devanox\Core\Helpers\tenancy;

beforeEach(function (): void {
    $this->installedFile = storage_path('installed');

    if (file_exists($this->installedFile)) {
        File::delete($this->installedFile);
    }

    License::query()->delete();
    cleanModulesDirectory();
});

afterEach(function (): void {
    if (file_exists($this->installedFile)) {
        File::delete($this->installedFile);
    }

    cleanModulesDirectory();

    Prompt::fallbackWhen(false);
    app()->detectEnvironment(fn (): string => 'testing');
});

function assertCommandOutput(string $command, array $options, int $expectedStatus, array $expected, array $notExpected = []): void
{
    $status = Artisan::call($command, $options);
    $output = Artisan::output();

    expect($status)->toBe($expectedStatus);

    foreach ($expected as $text) {
        expect($output)->toContain($text);
    }

    foreach ($notExpected as $text) {
        expect($output)->not->toContain($text);
    }
}

it('lists all modules', function (): void {
    createFakeModule('Alpha', ['id' => 'alpha', 'version' => '1.0.0']);
    createFakeModule('Beta', ['id' => 'beta', 'version' => '2.0.0'], true);

    assertCommandOutput('module:list', [], 0, ['Alpha', 'Beta']);
});

it('lists only enabled modules', function (): void {
    createFakeModule('Enabled', ['id' => 'enabled'], true);
    createFakeModule('Disabled', ['id' => 'disabled'], false);

    assertCommandOutput('module:list', ['--enabled' => true], 0, ['Enabled'], ['Disabled']);
});

it('lists only disabled modules', function (): void {
    createFakeModule('Enabled', ['id' => 'enabled'], true);
    createFakeModule('Disabled', ['id' => 'disabled'], false);

    assertCommandOutput('module:list', ['--disabled' => true], 0, ['Disabled'], ['Enabled']);
});

it('reports no modules found', function (): void {
    assertCommandOutput('module:list', [], 0, ['No modules found']);
});

it('enables a module with valid license', function (): void {
    createFakeModule('EnableMe', ['id' => 'enable-me'], false);
    License::query()->create(signedAttributes([
        'key' => 'module-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => true,
        'module_name' => 'EnableMe',
    ]));

    assertCommandOutput('module:enable', ['module' => 'EnableMe'], 0, ['EnableMe enabled successfully']);
});

it('fails enabling a module without license', function (): void {
    createFakeModule('EnableMe', ['id' => 'enable-me'], false);

    assertCommandOutput('module:enable', ['module' => 'EnableMe'], 1, ['does not have a valid license']);
});

it('warns enabling an already enabled module', function (): void {
    createFakeModule('AlreadyEnabled', ['id' => 'already-enabled'], true);

    assertCommandOutput('module:enable', ['module' => 'AlreadyEnabled'], 0, ['already enabled']);
});

it('fails enabling nonexistent module', function (): void {
    assertCommandOutput('module:enable', ['module' => 'Missing'], 1, ['does not exist']);
});

it('disables a module', function (): void {
    createFakeModule('DisableMe', ['id' => 'disable-me'], true);

    assertCommandOutput('module:disable', ['module' => 'DisableMe'], 0, ['DisableMe disabled successfully']);
});

it('warns disabling an already disabled module', function (): void {
    createFakeModule('AlreadyDisabled', ['id' => 'already-disabled'], false);

    assertCommandOutput('module:disable', ['module' => 'AlreadyDisabled'], 0, ['already disabled']);
});

it('fails disabling nonexistent module', function (): void {
    assertCommandOutput('module:disable', ['module' => 'Missing'], 1, ['does not exist']);
});

it('prompts to select module to disable', function (): void {
    createFakeModule('DisablePrompt', ['id' => 'disable-prompt'], true);

    $this->artisan('module:disable')
        ->expectsChoice('Which module do you want to disable?', 'DisablePrompt', ['DisablePrompt'])
        ->assertSuccessful();
});

it('disables all modules when forced', function (): void {
    createFakeModule('DisableAll1', ['id' => 'disable-all-1'], true);
    createFakeModule('DisableAll2', ['id' => 'disable-all-2'], true);

    assertCommandOutput('module:disable', ['--all' => true, '--force' => true], 0, ['All valid modules disabled successfully!']);

    expect(Module::isDisabled('DisableAll1'))->toBeTrue();
    expect(Module::isDisabled('DisableAll2'))->toBeTrue();
});

it('fails to disable a single module on exception', function (): void {
    createFakeModule('DisableFail', ['id' => 'disable-fail'], true);

    Event::shouldReceive('dispatch')->andThrow(new Exception('Event failure'));

    assertCommandOutput('module:disable', ['module' => 'DisableFail'], 1, ['Failed to disable module DisableFail: Event failure']);
});

it('fails to disable all modules on exception', function (): void {
    createFakeModule('DisableAllFail', ['id' => 'disable-all-fail'], true);

    Event::shouldReceive('dispatch')->andThrow(new Exception('Event failure'));

    assertCommandOutput('module:disable', ['--all' => true, '--force' => true], 1, [
        'Failed to disable module DisableAllFail: Event failure',
        'Finished with some errors.',
    ]);
});

it('fails to enable a single module on exception', function (): void {
    createFakeModule('EnableFail', ['id' => 'enable-fail'], false);
    License::query()->create(signedAttributes([
        'key' => 'key1', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnableFail',
        'purchase_at' => now(), 'support_until' => now()->addYear(), 'last_checked_at' => now(),
    ]));

    Event::shouldReceive('dispatch')->andThrow(new Exception('Event failure'));

    assertCommandOutput('module:enable', ['module' => 'EnableFail'], 1, ['Failed to enable module EnableFail: Event failure']);
});

it('fails to enable all modules on exception', function (): void {
    createFakeModule('EnableAllFail', ['id' => 'enable-all-fail'], false);
    License::query()->create(signedAttributes([
        'key' => 'key2', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnableAllFail',
        'purchase_at' => now(), 'support_until' => now()->addYear(), 'last_checked_at' => now(),
    ]));

    Event::shouldReceive('dispatch')->andThrow(new Exception('Event failure'));

    assertCommandOutput('module:enable', ['--all' => true, '--force' => true], 1, [
        'Failed to enable module EnableAllFail: Event failure',
        'Finished with some errors.',
    ]);
});

it('warns when disabling all modules and some are already disabled', function (): void {
    createFakeModule('DisableAllAlready', ['id' => 'disable-all-already'], false); // Already disabled

    assertCommandOutput('module:disable', ['--all' => true, '--force' => true], 0, [
        'Module DisableAllAlready is already disabled!',
    ]);
});

it('warns when enabling all modules and some are already enabled', function (): void {
    createFakeModule('EnableAllAlready', ['id' => 'enable-all-already'], true); // Already enabled

    assertCommandOutput('module:enable', ['--all' => true, '--force' => true], 0, [
        'Module EnableAllAlready is already enabled!',
    ]);
});

it('fails to enable all modules when a license is invalid', function (): void {
    createFakeModule('EnableAllInvalidLicense', ['id' => 'enable-all-invalid'], false);

    assertCommandOutput('module:enable', ['--all' => true, '--force' => true], 1, [
        'Module EnableAllInvalidLicense does not have a valid license!',
        'Finished with some errors.',
    ]);
});

it('fails to disable all modules without force and no interaction', function (): void {
    // If not forced, it prompts. Without interaction, it might fail or return SUCCESS if we mock the prompt or just run it with --no-interaction
    // Actually we can use expectsConfirmation
    $this->artisan('module:disable', ['--all' => true])
        ->expectsConfirmation('Are you sure you want to disable all modules?', 'yes')
        ->assertSuccessful();
});

it('warns when no modules to disable via prompt', function (): void {
    // Ensure no enabled modules
    $this->artisan('module:disable')
        ->expectsOutputToContain('There are no enabled modules to disable.')
        ->assertSuccessful();
});

// Unix file permissions are not enforced on Windows, so chmod cannot make the module directory read-only.
it('handles exception when disabling a module', function (): void {
    createFakeModule('DisableError', ['id' => 'disable-error'], true);

    $path = Module::path('DisableError', true);
    // Make the enable file read-only, wait, actually make the directory read-only so unlink fails
    chmod(dirname($path), 0444);

    try {
        $this->artisan('module:disable', ['module' => 'DisableError'])
            ->assertFailed();
    } finally {
        chmod(dirname($path), 0755);
    }
})->skipOnWindows();

it('cancels disabling all modules', function (): void {
    $this->artisan('module:disable', ['--all' => true])
        ->expectsConfirmation('Are you sure you want to disable all modules?', 'no')
        ->expectsOutputToContain('Action canceled.')
        ->assertSuccessful();
});

it('prompts to select module to enable', function (): void {
    createFakeModule('EnablePrompt', ['id' => 'enable-prompt'], false);
    License::query()->create(signedAttributes(['key' => 'enable-prompt', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnablePrompt', 'purchase_at' => now(), 'support_until' => now()->addYear(), 'last_checked_at' => now()]));

    $this->artisan('module:enable')
        ->expectsChoice('Which module do you want to enable?', 'EnablePrompt', ['EnablePrompt'])
        ->assertSuccessful();
});

it('warns when no modules to enable via prompt', function (): void {
    // Ensure no disabled modules
    $this->artisan('module:enable')
        ->expectsOutputToContain('There are no disabled modules to enable.')
        ->assertSuccessful();
});

it('enables all modules when forced', function (): void {
    createFakeModule('EnableAll1', ['id' => 'enable-all-1'], false);
    License::query()->create(signedAttributes(['key' => 'enable-all-1', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnableAll1', 'purchase_at' => now(), 'support_until' => now()->addYear(), 'last_checked_at' => now()]));

    assertCommandOutput('module:enable', ['--all' => true, '--force' => true], 0, ['All valid modules processed successfully.']);
});

it('cancels enabling all modules', function (): void {
    $this->artisan('module:enable', ['--all' => true])
        ->expectsConfirmation('Are you sure you want to enable all modules?', 'no')
        ->expectsOutputToContain('Action canceled.')
        ->assertSuccessful();
});

it('enables all modules with confirmation', function (): void {
    $this->artisan('module:enable', ['--all' => true])
        ->expectsConfirmation('Are you sure you want to enable all modules?', 'yes')
        ->assertSuccessful();
});

// Unix file permissions are not enforced on Windows, so chmod cannot make the module directory read-only.
it('handles exception when enabling a module', function (): void {
    createFakeModule('EnableError', ['id' => 'enable-error'], false);
    License::query()->create(['key' => 'enable-error', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnableError', 'purchase_at' => now(), 'support_until' => now()->addYear()]);

    $path = Module::path('EnableError', true);
    chmod(dirname($path), 0444);

    try {
        $this->artisan('module:enable', ['module' => 'EnableError'])
            ->assertFailed();
    } finally {
        chmod(dirname($path), 0755);
    }
})->skipOnWindows();

it('migrates enabled modules', function (): void {
    createFakeModule('MigrateMe', ['id' => 'migrate-me'], true, [
        'Database' . DIRECTORY_SEPARATOR . 'Migrations',
    ]);

    $migrationPath = Module::pathFor('MigrateMe', 'migrations');
    File::put($migrationPath . DIRECTORY_SEPARATOR . '2025_01_01_000000_create_test_table.php', '<?php
return new class extends \Illuminate\Database\Migrations\Migration {
public function up() { ' . Schema::class . '::create(\'test_table\', function ($table) { $table->id(); }); }
public function down() { ' . Schema::class . '::dropIfExists(\'test_table\'); }
};
');

    assertCommandOutput('module:migrate', [], 0, ['Module migrations completed successfully']);
});

it('migrates enabled modules after their required modules', function (): void {
    createFakeModule('Alpha', [
        'id' => '00000000-0000-4000-8000-000000000001',
        'requiredModules' => ['00000000-0000-4000-8000-000000000002'],
    ], true, ['Database' . DIRECTORY_SEPARATOR . 'Migrations']);
    createFakeModule('Beta', [
        'id' => '00000000-0000-4000-8000-000000000002',
        'requiredModules' => [' 00000000-0000-4000-8000-000000000003 '],
    ], true, ['Database' . DIRECTORY_SEPARATOR . 'Migrations']);
    createFakeModule('Gamma', [
        'id' => '00000000-0000-4000-8000-000000000003',
    ], true, ['Database' . DIRECTORY_SEPARATOR . 'Migrations']);
    createFakeModule('Delta', [], true, ['Database' . DIRECTORY_SEPARATOR . 'Migrations']);

    /** @var array<int, string> $migrated */
    $migrated = [];

    Artisan::command('migrate {--path=} {--force} {--database=?} {--pretend=?} {--seed=?} {--step=?}', function () use (&$migrated): int {
        /** @var string $path */
        $path = $this->option('path');
        $migrated[] = basename(dirname($path, 2));

        return 0;
    });

    $this->artisan('module:migrate', ['--force' => true])
        ->assertSuccessful();

    expect($migrated)->toBe(['Gamma', 'Beta', 'Alpha', 'Delta']);
});

it('migrates only the requested module and its dependencies once in dependency order', function (): void {
    createFakeModule('Payments', ['id' => 'payments', 'requiredModules' => ['invoices', 'customers']], true);
    createFakeModule('Invoices', ['id' => 'invoices', 'requiredModules' => [' CUSTOMERS ']], true);
    createFakeModule('Customers', ['id' => 'customers'], true);
    createFakeModule('Unrelated', ['id' => 'unrelated', 'requiredModules' => ['missing']], true);

    $migrated = [];
    Artisan::command('migrate {--path=} {--force} {--pretend}', function () use (&$migrated): int {
        $migrated[] = [basename(dirname($this->option('path'), 2)), $this->option('pretend')];

        return 0;
    });

    $this->artisan('module:migrate', ['module' => 'payments', '--pretend' => true])->assertSuccessful();

    expect($migrated)->toBe([['Customers', true], ['Invoices', true], ['Payments', true]]);
});

it('rejects invalid dependencies before running any module migrations', function (string $required, string $message, bool $remainsEnabled): void {
    createFakeModule('Accounts', ['id' => 'accounts'], true);
    createFakeModule('Contracts', ['id' => 'contracts', 'requiredModules' => [$required]], true);
    createFakeModule('Customers', ['id' => 'customers', 'requiredModules' => ['contracts']], true);
    createFakeModule('Disabled', ['id' => 'disabled'], false);

    Artisan::command('migrate {--path=} {--force}', function (): never {
        throw new LogicException('Migration started before all dependencies were validated.');
    });

    assertCommandOutput('module:migrate', [], 1, [$message]);

    expect(Module::isEnabled('Contracts'))->toBe($remainsEnabled);
})->with([
    'missing module' => ['missing', 'Contracts requires unavailable module ID missing', false],
    'disabled module' => ['disabled', 'Contracts requires unavailable module ID disabled', false],
    'self dependency' => ['contracts', 'Contracts -> Contracts', true],
    'circular dependency' => ['customers', 'Contracts -> Customers -> Contracts', true],
]);

it('keeps the module enabled when a migration preview finds a missing dependency', function (): void {
    createFakeModule('Contracts', ['id' => 'contracts', 'requiredModules' => ['customers']], true);

    $this->artisan('module:migrate', ['module' => 'Contracts', '--pretend' => true])->assertFailed();

    expect(Module::isEnabled('Contracts'))->toBeTrue();
});

it('rejects a central-only dependency of a requested tenant module', function (): void {
    createFakeModule('Contracts', ['id' => 'contracts', 'requiredModules' => ['customers']], true);
    createFakeModule('Customers', ['id' => 'customers', 'availability' => 'central'], true);

    $tenant = new Tenant;
    $tenant->id = 'test_tenant';
    $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
    $tenant->setRelation('domains', new Collection);

    tenancy()->run($tenant, function (): void {
        assertCommandOutput('module:migrate', ['module' => 'Contracts'], 1, [
            'Contracts requires unavailable module ID customers',
        ], ['Migrating module']);
    });

    expect(Module::isEnabled('Contracts'))->toBeTrue();
});

it('reports no enabled modules for migrate', function (): void {
    createFakeModule('Disabled', ['id' => 'disabled'], false);

    assertCommandOutput('module:migrate', [], 0, ['No enabled modules found']);
});

it('fails migrating nonexistent module', function (): void {
    assertCommandOutput('module:migrate', ['module' => 'Missing'], 1, ['does not exist']);
});

it('warns migrating disabled module', function (): void {
    createFakeModule('DisabledMigrate', ['id' => 'disabled-migrate'], false);
    assertCommandOutput('module:migrate', ['module' => 'DisabledMigrate'], 1, ['is disabled']);
});

it('migrates specific module with options', function (): void {
    createFakeModule('MigrateSpecific', ['id' => 'migrate-specific'], true);

    // We can use pretend to avoid actually running
    $this->artisan('module:migrate', [
        'module' => 'MigrateSpecific',
        '--database' => 'testing',
        '--pretend' => true,
        '--seed' => true,
        '--step' => true,
    ])->assertSuccessful();
});

it('fails to migrate when migrate command fails', function (): void {
    createFakeModule('MigrateFail', ['id' => 'migrate-fail'], true);

    // Mock the command output
    Artisan::command('migrate {--path=} {--force} {--database=?} {--pretend=?} {--seed=?} {--step=?}', function (): int {
        return 1; // Failure
    });

    assertCommandOutput('module:migrate', ['module' => 'MigrateFail'], 1, ['Migration failed']);
});

it('cancels migration in production without force', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('module:migrate')
        ->expectsConfirmation('Application is in production! Do you wish to run module migrations?', 'no')
        ->expectsOutputToContain('Action canceled.')
        ->assertSuccessful();
});

it('reports migration table not found', function (): void {
    $repository = Mockery::mock(DatabaseMigrationRepository::class);
    $repository->shouldReceive('repositoryExists')->once()->andReturn(false);

    $migrator = Mockery::mock(Migrator::class, [
        $repository,
        resolve(ConnectionResolverInterface::class),
        resolve(Filesystem::class),
    ])->makePartial();

    $migrator->shouldReceive('usingConnection')->andReturnUsing(fn ($name, $callback) => $callback());

    $command = new MigrateCheck($migrator);
    $command->setLaravel($this->app);

    $output = new BufferedOutput;
    $statusCode = $command->run(new ArrayInput([]), $output);

    expect($statusCode)->toBe(1); // Command::FAILURE
});

it('reports pending migrations found', function (): void {
    $migrationPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'migrate_check_' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($migrationPath);
    File::put($migrationPath . DIRECTORY_SEPARATOR . '2025_01_01_000000_fake_pending.php', '<?php return new class extends \Illuminate\Database\Migrations\Migration {};');

    try {
        assertCommandOutput('migrate:check', ['--path' => [$migrationPath], '--realpath' => true], 1, ['Pending']);
    } finally {
        File::deleteDirectory($migrationPath);
    }
});

it('checks pending migrations', function (): void {
    Artisan::call('migrate');

    assertCommandOutput('migrate:check', [], 0, ['No pending migrations found']);
});

it('deletes garbage licenses during check', function (): void {
    DB::table('licenses')->insert([
        'key' => '',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    assertCommandOutput('devanox:license-check', [], 0, ['Deleted 1 garbage license']);
});

it('checks license status successfully', function (): void {
    config(['app.version' => '1.0.0']);

    Http::fake([
        '*' => Http::response(json_encode([
            'status' => 'success',
            'data' => [
                'id' => 'valid-key',
                'purchase_code' => 'PC123',
                'type' => 'regular',
                'purchase_at' => '2025-01-01 00:00:00',
                'support_until' => '2026-01-01 00:00:00',
                'status' => 'valid',
                'offline_token' => ['token' => signedTestCertificate('valid-key')],
                'uuid' => TEST_SUBJECT, 'activation_id' => 1,
            ],
        ]), 200, ['Content-Type' => 'application/json']),
    ]);

    License::query()->create([
        'key' => 'valid-key', 'license_uuid' => TEST_SUBJECT, 'activation_id' => 1,
        'status' => 'active',
        'last_checked_at' => now()->subDays(2),
    ]);

    assertCommandOutput('devanox:license-check', [], 0, ['checked successfully']);
});

it('skips recently checked licenses', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'recent-key',
        'status' => 'valid',
        'last_checked_at' => now(),
    ]));

    Http::fake([
        '*' => Http::response('', 200),
    ]);

    assertCommandOutput('devanox:license-check', [], 0, ['skipped (recent)']);
});

it('cleans up log files and handles failures', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    // Test empty logs
    $files = glob($logPath . '/*.log');

    if ($files) {
        foreach ($files as $f) {
            File::delete($f);
        }
    }

    assertCommandOutput('app:clean-up', [], 0, ['No log files found']);

    file_put_contents($logPath . '/laravel.log', 'Test log');
    file_put_contents($logPath . '/browser.log', 'Browser log');

    assertCommandOutput('app:clean-up', [], 0, ['Cleared laravel.log', 'Cleared browser.log', 'Cleanup completed successfully']);

    expect(filesize($logPath . '/laravel.log'))->toBe(0)
        ->and(filesize($logPath . '/browser.log'))->toBe(0);

    // Test failure to clear
    file_put_contents($logPath . '/laravel.log', 'Test');
    File::shouldReceive('put')->with($logPath . '/laravel.log', '')->andReturn(false);
    File::shouldReceive('put')->with($logPath . '/browser.log', '')->andReturn(true);
    File::makePartial();

    assertCommandOutput('app:clean-up', [], 1, ['Failed to clear laravel.log']);
});

it('runs clean up in dry run mode and deletes old logs', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    File::put($logPath . '/laravel.log', 'content');
    $oldLogFile = $logPath . '/old-worker.log';
    File::put($oldLogFile, 'old log');
    touch($oldLogFile, now()->subDays(10)->timestamp); // Make it 10 days old

    assertCommandOutput('app:clean-up', ['--dry-run' => true], 0, [
        'DRY RUN MODE',
        'Would clear: laravel.log',
        'Would delete 1 old log file(s)',
        'old-worker.log',
    ]);

    expect(File::get($logPath . '/laravel.log'))->toBe('content')
        ->and(File::exists($oldLogFile))->toBeTrue();

    File::delete($oldLogFile);
});

it('deletes old logs successfully', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    $oldLogFile = $logPath . '/old-worker.log';
    File::put($oldLogFile, 'old log');
    touch($oldLogFile, now()->subDays(10)->timestamp);

    assertCommandOutput('app:clean-up', [], 0, [
        'Deleting 1 old log file(s) (older than 7 days)',
        'Deleted 1 old log file(s)',
        'Cleanup completed successfully',
    ]);

    expect(File::exists($oldLogFile))->toBeFalse();
});

it('does not delete logs if none are older than threshold', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    $recentLogFile = $logPath . '/recent-worker.log';
    File::put($recentLogFile, 'recent log');
    touch($recentLogFile, now()->subDays(2)->timestamp);

    assertCommandOutput('app:clean-up', [], 0, [
        'Cleanup completed successfully',
    ], ['Deleting old log file(s)']);

    expect(File::exists($recentLogFile))->toBeTrue();

    File::delete($recentLogFile);
});

it('fails to delete old logs when error occurs', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    $oldLogFile = $logPath . '/old-worker.log';
    File::put($oldLogFile, 'old log');
    touch($oldLogFile, now()->subDays(10)->timestamp);

    File::shouldReceive('delete')->with([$oldLogFile])->andReturn(false);
    File::makePartial();

    assertCommandOutput('app:clean-up', [], 1, [
        'Failed to delete old log file(s)',
    ]);
});

it('does not delete logs that are recent', function (): void {
    $logPath = storage_path('logs');

    if (! is_dir($logPath)) {
        mkdir($logPath, 0o755, true);
    }

    $recentLogFile = $logPath . '/recent-worker.log';
    File::put($recentLogFile, 'recent log');
    touch($recentLogFile, now()->subDays(1)->timestamp); // Only 1 day old

    assertCommandOutput('app:clean-up', [], 0, []);

    expect(File::exists($recentLogFile))->toBeTrue();

    File::delete($recentLogFile);
});

it('deletes garbage licenses', function (): void {
    License::query()->create(['key' => '', 'status' => 'invalid', 'is_module' => false, 'module_name' => null]);

    assertCommandOutput('devanox:license-check', [], 0, ['Deleted 1 garbage license(s)']);
});

it('ignores runtime server url config override during license check', function (): void {
    config(['core.url.server' => 'https://attacker.example.test']);
    License::query()->create(['key' => 'valid-key', 'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'status' => 'valid', 'is_module' => false, 'module_name' => null]);

    Http::fake([
        LicenseConfig::serverUrl() . '/api/license/verify' => Http::response([
            'status' => 'success',
            'data' => [
                'status' => 'valid',
                'purchase_at' => now()->subMonth()->toIso8601String(), ...signedResponse('valid-key')['data'],
            ],
        ], 200),
    ]);

    assertCommandOutput('devanox:license-check', [], 0, ['checked successfully']);
    Http::assertSent(fn (Request $request): bool => $request->url() === LicenseConfig::serverUrl() . '/api/license/verify');
});

it('preserves license on empty data', function (): void {
    License::query()->create(['license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'empty-data-key', 'status' => 'valid', 'is_module' => false, 'module_name' => null]);

    Http::fake([
        '*' => Http::response(['status' => 'success'], 200),
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['invalid response data; the existing license status was preserved']);
});

it('handles exception during license check', function (): void {
    License::query()->create(['license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'exception-key', 'status' => 'valid', 'is_module' => false, 'module_name' => null]);

    Http::fake([
        '*' => function (): void {
            throw new Exception('Connection failed');
        },
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['Failed to check license']);
});

it('skips check when server returns 5xx error', function (): void {
    License::query()->create(['license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'server-error-key', 'status' => 'valid', 'is_module' => false, 'module_name' => null]);

    Http::fake([
        '*' => Http::response(['message' => 'Internal Server Error'], 500),
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['License server unavailable (5xx error)']);
});

it('preserves license when http 200 status is not success', function (): void {
    License::query()->create(['license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'invalid-status-key', 'status' => 'valid', 'is_module' => false, 'module_name' => null]);

    Http::fake([
        '*' => Http::response(['status' => 'error', 'message' => 'Invalid license'], 200),
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['unexpected response; the existing license status was preserved']);
});

it('fails module license check when module id is missing and invalidates on 403 error', function (): void {
    createFakeModule('NoIdLicense', [], true);
    License::query()->create([
        'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'mod-no-id',
        'status' => 'valid',
        'is_module' => true,
        'module_name' => 'NoIdLicense',
        'last_checked_at' => now()->subDays(2),
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['module identifier not found']);

    License::query()->delete();
    $rejected = License::query()->create([
        'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'rejected-key',
        'status' => 'valid',
        'is_module' => false,
        'last_checked_at' => now()->subDays(2),
    ]);

    Http::fake([
        '*' => Http::response(['status' => 'error', 'message' => 'Revoked'], 403),
    ]);

    assertCommandOutput('devanox:license-check', [], 1, ['has been invalidated']);
    expect($rejected->fresh()?->status)->toBe('invalid');
});

it('migrates module with tenant migrations', function (): void {
    createFakeModule('TenantMigrateSpecific', ['id' => 'tenant-migrate-specific'], true, [
        'Database' . DIRECTORY_SEPARATOR . 'Migrations' . DIRECTORY_SEPARATOR . 'tenant',
    ]);

    $tenantClass = config('tenancy.models.tenant', Tenant::class);
    $tenant = new $tenantClass;
    $tenant->id = 'test_tenant';
    $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
    $tenant->setRelation('domains', new Collection);

    tenancy()->setTenant($tenant);

    Http::fake();
    expect(fn () => Module::disable('TenantMigrateSpecific'))->toThrow(RuntimeException::class, 'central application')
        ->and(fn () => Module::enable('TenantMigrateSpecific'))->toThrow(RuntimeException::class, 'central application')
        ->and(fn (): array => App::verifyLicense('not-submitted'))->toThrow(Exception::class, 'central application')
        ->and(method_exists(App::class, 'deactivateLicenseKey'))->toBeFalse()
        ->and(Module::isEnabled('TenantMigrateSpecific'))->toBeTrue();
    $this->artisan('devanox:license-check')->assertFailed();
    Http::assertNothingSent();

    $path = Module::pathFor('TenantMigrateSpecific', 'migrations');
    Artisan::command('migrate {--path=} {--force} {--database=} {--pretend}', function () use ($path): int {
        expect(base_path($this->option('path')))->toBe($path);

        return 0;
    });

    $this->artisan('module:migrate', [
        'module' => 'TenantMigrateSpecific',
        '--database' => 'testing',
        '--pretend' => true,
    ])->assertSuccessful();

    tenancy()->unsetTenant();
});

it('checks pending migrations for tenant', function (): void {
    $centralMigrations = DB::table('migrations')->get()->map(fn (object $migration): array => (array) $migration)->all();
    $tenantClass = config('tenancy.models.tenant', Tenant::class);
    $tenant = new $tenantClass;
    $tenant->id = 'test_tenant';
    $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
    $tenant->setRelation('domains', new Collection);

    tenancy()->setTenant($tenant);
    Schema::create('migrations', function ($table): void {
        $table->increments('id');
        $table->string('migration');
        $table->integer('batch');
    });
    DB::table('migrations')->insert($centralMigrations);

    assertCommandOutput('migrate:check', [], 0, ['No pending migrations found']);

    tenancy()->unsetTenant();
});

it('refreshes a one-day license before its offline window closes without forcing', function (): void {
    Http::fake(['*' => Http::response(signedResponse('short-window'))]);
    $license = License::query()->create([
        'key' => 'short-window', 'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'purchase_at' => now()->subWeek(), 'status' => 'valid',
        'last_checked_at' => now()->subHours(21),
    ]);

    $this->artisan('devanox:license-check')->assertSuccessful();
    Http::assertSentCount(1);
    expect($license->refresh()->last_checked_at->timestamp)->toBe(now()->timestamp);
});

it('keeps the last certificate and check time on an unusable refresh', function (?array $token): void {
    $license = License::query()->create([
        'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'key' => 'original', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now()->subDays(2),
        'signature' => 'prior-certificate',
    ]);
    $checked = $license->last_checked_at;
    Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['status' => 'valid', 'offline_token' => $token]])]);
    $this->artisan('devanox:license-check')->assertFailed();
    expect($license->refresh()->signature)->toBe('prior-certificate')
        ->and($license->last_checked_at)->toEqual($checked);
})->with([null, [['token' => 'broken']]]);

it('distributes stable UTC slots and sends only one normal refresh per day', function (int $days): void {
    $hours = [];

    foreach (range(1, 48) as $host) {
        config(['app.url' => "https://site-{$host}.test"]);
        $hours[] = License::verificationHour();
    }

    expect(count(array_unique($hours)))->toBeGreaterThan(12);
    signedTestCertificate('daily');
    $hour = License::verificationHour();
    expect($hour)->toBe(crc32(mb_strtolower(TEST_APP_ID . '|https://example.com')) % 24);
    $this->travelTo(today('UTC')->setHour($hour));
    License::query()->create(signedAttributes([
        'key' => 'daily', 'status' => 'valid', 'last_checked_at' => now(),
        'signature' => signedTestCertificate('daily', null, ['exp' => now()->addDays($days)->timestamp]),
    ]));
    Http::fake(static fn () => Http::response(signedResponse('daily', null, ['exp' => now()->addDays($days)->timestamp])));

    foreach (range(1, 49) as $tick) {
        $this->travel(1)->hour();
        $this->artisan('devanox:license-check')->assertSuccessful();
        Http::assertSentCount(intdiv($tick, 24));
    }

    Http::assertSent(fn (Request $request): bool => $request['refresh'] === true && $request['activation_id'] === 1);
})->with([1, 7]);

it('backs off under a scoped lock without renewing offline access until recovery', function (): void {
    $this->freezeTime();
    $license = License::query()->create(signedAttributes(['key' => 'retry', 'status' => 'valid', 'last_checked_at' => now()->subDay()]));
    $checked = $license->last_checked_at;
    $signature = $license->signature;
    Http::fakeSequence()->push([], 503)->push([], 429)->push([], 502)->push([], 503)
        ->push(signedResponse('retry', null, ['exp' => now()->addDays(7)->timestamp]));
    Cache::lock('license.verify.core', 60)->get(function (): void {
        $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
        Http::assertNothingSent();
    });

    foreach ([3600, 7200, 14400, 21600] as $index => $delay) {
        $this->artisan('devanox:license-check', ['--force' => $index === 0])->assertFailed();
        expect($license->refresh()->last_checked_at)->toEqual($checked)
            ->and($license->signature)->toBe($signature)
            ->and($license->refresh_after->timestamp - now()->timestamp)->toBeBetween((int) ($delay * 0.75), $delay);
        $this->artisan('devanox:license-check')->assertSuccessful();
        Http::assertSentCount($index + 1);
        $this->travelTo($license->refresh_after);
    }

    $this->artisan('devanox:license-check')->assertSuccessful();
    expect($license->refresh()->refresh_after)->toBeNull()->and($license->refresh_failures)->toBe(0)
        ->and($license->isValid())->toBeTrue()->and($license->last_checked_at->timestamp)->toBe(now()->timestamp);
    Http::assertSentCount(5);
});

it('clears only the denied scope and never retries revoked or incomplete activations', function (): void {
    $license = License::query()->create(signedAttributes(['key' => 'denied', 'status' => 'valid', 'last_checked_at' => now()]));
    createFakeModule('Reports', ['id' => TEST_MODULE_ID]);
    License::query()->create(['key' => 'incomplete', 'is_module' => true, 'module_name' => 'Reports']);
    Cache::put('license.valid.core', true);
    Cache::put('license.valid.Other', true);
    Http::fake(['*' => Http::response(['status' => 'error', 'message' => 'Revoked'], 403)]);
    $this->artisan('devanox:license-check', ['--force' => true])->assertFailed();
    expect($license->refresh()->signature)->toBeNull()->and($license->isValid())->toBeFalse()
        ->and(Cache::has('license.valid.core'))->toBeFalse()->and(Cache::has('license.valid.Other'))->toBeTrue();
    $this->travel(8)->days();
    $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
    Http::assertSentCount(1);
});

it('discards a delayed response after the licensed scope is replaced', function (bool $denied): void {
    $license = License::query()->create(signedAttributes(['key' => 'old', 'status' => 'valid', 'last_checked_at' => now()]));
    Http::fake(static function () use ($license, $denied) {
        $license->refresh()->commitResult(signedAttributes(['key' => 'new', 'status' => 'valid', 'last_checked_at' => now()]));

        return $denied ? Http::response(['status' => 'error'], 403) : Http::response(signedResponse('old'));
    });
    $this->artisan('devanox:license-check', ['--force' => true])->assertFailed();
    expect($license->refresh()->key)->toBe('new')->and($license->isValid())->toBeTrue()
        ->and($license->refresh_after)->toBeNull()->and($license->revision)->toBe(1);
})->with([true, false]);

it('skips uninstalled modules and licenses concurrently replaced before acquiring the lock', function (): void {
    License::query()->create(['key' => 'absent', 'is_module' => true, 'module_name' => 'RemovedModule']);
    $record = License::query()->create(signedAttributes(['key' => 'pending', 'status' => 'valid', 'last_checked_at' => now()]));
    License::retrieved(static function (License $license) use ($record): void {
        if ($license->id === $record->id && $license->revision === 0) {
            License::query()->whereKey($record->id)->update(['revision' => 1]);
        }
    });
    Http::fake();
    $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
    Http::assertNothingSent();
    expect($record->refresh()->revision)->toBe(1);
});

it('drops module access on the first due retry after an offline seat was transferred', function (string $denial): void {
    $this->freezeTime();
    createFakeModule('Reports', ['id' => TEST_MODULE_ID]);
    $license = License::query()->create(signedAttributes([
        'key' => 'moved', 'module_name' => 'Reports', 'is_module' => true, 'status' => 'valid',
        'last_checked_at' => now(), 'signature' => signedTestCertificate('moved', TEST_MODULE_ID, ['features' => ['reports']]),
    ]));
    $original = $license->signature;
    Http::fake([LicenseConfig::serverUrl() . '/api/license/verify' => Http::sequence()
        ->push(['status' => 'error'], 503)
        ->push(['status' => 'success', 'data' => ['status' => $denial]])]);

    $this->artisan('devanox:license-check', ['--force' => true])->assertFailed();
    expect($license->refresh()->signature)->toBe($original)
        ->and($license->verifiedFeatures())->toBe(['reports'])
        ->and(License::isValidLicense('Reports'))->toBeTrue();
    $due = $license->refresh_after;
    $this->travelTo($due->copy()->subSecond());
    $this->artisan('devanox:license-check')->assertSuccessful();
    Http::assertSentCount(1);

    $this->travelTo($due);
    $this->artisan('devanox:license-check')->assertFailed();
    expect($license->refresh()->signature)->toBeNull()
        ->and($license->refresh_after)->toBeNull()
        ->and($license->verifiedFeatures())->toBe([])
        ->and(License::isValidLicense('Reports'))->toBeFalse();
    $this->travel(2)->days();
    $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
    Http::assertSentCount(2);
    Http::assertNotSent(static fn (Request $request): bool => $request['refresh'] !== true || $request['activation_id'] !== 1);
})->with(['released', 'revoked', 'invalid_activation']);
