<?php

declare(strict_types=1);

use Devanox\Core\Events\ModuleDisabled;
use Devanox\Core\Events\ModuleEnabled;
use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    cleanModulesDirectory();
});

afterEach(function (): void {
    cleanModulesDirectory();
});

it('lists all module directories', function (): void {
    createFakeModule('Alpha', ['id' => 'alpha']);
    createFakeModule('Beta', ['id' => 'beta']);

    expect(Module::all())->toContain('Alpha', 'Beta');
});

it('builds module path', function (): void {
    $modulePath = config('core.module_path', 'modules');

    expect(Module::path('Alpha'))->toBe($modulePath . DIRECTORY_SEPARATOR . 'Alpha')
        ->and(Module::path('Alpha', true))->toBe(base_path($modulePath . DIRECTORY_SEPARATOR . 'Alpha'))
        ->and(Module::path('Alpha', false, true))->toBe($modulePath . DIRECTORY_SEPARATOR . 'Alpha' . DIRECTORY_SEPARATOR . 'enable');
});

it('checks module existence', function (): void {
    createFakeModule('Exists', ['id' => 'exists']);

    expect(Module::exist('Exists'))->toBeTrue()
        ->and(Module::exist('Missing'))->toBeFalse();
});

it('checks enabled and disabled state', function (): void {
    createFakeModule('Enabled', ['id' => 'enabled'], true);
    createFakeModule('Disabled', ['id' => 'disabled'], false);

    expect(Module::isEnabled('Enabled'))->toBeTrue()
        ->and(Module::isDisabled('Disabled'))->toBeTrue()
        ->and(Module::isEnabled('Disabled'))->toBeFalse();
});

it('returns module info', function (): void {
    $id = '11111111-1111-4111-8111-111111111111';
    createFakeModule('InfoMod', ['id' => $id, 'version' => '1.2.3'], true);

    $info = Module::info('InfoMod');

    expect($info->id)->toBe($id)
        ->and($info->name)->toBe('InfoMod')
        ->and($info->prefix)->toBe('info-mod')
        ->and($info->enabled)->toBeTrue()
        ->and($info->is_valid)->toBeTrue()
        ->and($info->namespace)->toBe('Modules\\InfoMod');
});

it('marks module invalid without uuid id', function (): void {
    createFakeModule('Invalid', ['version' => '1.0.0']);
    createFakeModule('SlugInvalid', ['id' => 'slug-id', 'version' => '1.0.0']);

    expect(Module::isValid('Invalid'))->toBeFalse()
        ->and(Module::info('Invalid')->is_valid)->toBeFalse()
        ->and(Module::isValid('SlugInvalid'))->toBeFalse();
});

it('prevents duplicate enabled module ids and collisions with app id', function (): void {
    $appId = '22222222-2222-4222-8222-222222222222';
    $sharedId = '33333333-3333-4333-8333-333333333333';
    config(['app.id' => $appId]);

    createFakeModule('FirstMod', ['id' => $sharedId], true);
    createFakeModule('DupMod', ['id' => mb_strtoupper($sharedId)], false);
    createFakeModule('AppClone', ['id' => mb_strtoupper($appId)], false);
    Module::clearCache();

    expect(fn () => Module::enable('DupMod'))->toThrow(RuntimeException::class, 'shares identifier')
        ->and(fn () => Module::enable('AppClone'))->toThrow(RuntimeException::class, 'cannot reuse application identifier')
        ->and(Module::isRegisterForApp('AppClone'))->toBeNull();

    // Even if enable file exists already, assertUniqueIds() catches both violations
    File::put(Module::path('DupMod', true, true), '');
    Module::clearCache();
    expect(fn () => Module::assertUniqueIds())->toThrow(RuntimeException::class, 'shares identifier');

    File::delete(Module::path('DupMod', true, true));
    File::put(Module::path('AppClone', true, true), '');
    Module::clearCache();
    expect(fn () => Module::assertUniqueIds())->toThrow(RuntimeException::class, 'cannot reuse application identifier');
});

it('gets module config with caching', function (): void {
    createFakeModule('ConfigMod', ['id' => 'config-id', 'key' => 'value']);

    $config = Module::config('ConfigMod');

    expect($config['id'])->toBe('config-id')
        ->and($config['key'])->toBe('value');

    Module::clearCache();

    expect(Module::config('ConfigMod'))->toBe($config);
});

it('returns empty config for missing module', function (): void {
    expect(Module::config('Missing'))->toBe([]);
});

it('clears module cache', function (): void {
    createFakeModule('CacheMod', ['id' => 'cache-id']);

    $before = Module::get()->count();

    createFakeModule('CacheMod2', ['id' => 'cache-id-2']);
    Module::clearCache();

    expect(Module::get())->toHaveCount($before + 1);
});

it('enables a module', function (): void {
    Event::fake([ModuleEnabled::class]);

    createFakeModule('EnableMe', ['id' => 'enable-me'], false);

    License::query()->create(signedAttributes([
        'key' => 'module-key', 'is_module' => true, 'module_name' => 'EnableMe',
        'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now(),
    ]));
    Module::enable('EnableMe');

    expect(Module::isEnabled('EnableMe'))->toBeTrue();
    Event::assertDispatched(ModuleEnabled::class, fn (ModuleEnabled $event): bool => $event->module === 'EnableMe');
});

it('disables a module and dependents', function (): void {
    Event::fake([ModuleDisabled::class]);

    createFakeModule('Parent', ['id' => 'parent-id'], true);
    createFakeModule('Child', ['id' => 'child-id', 'requiredModules' => ['parent-id']], true);

    Module::disable('Parent');

    expect(Module::isEnabled('Parent'))->toBeFalse()
        ->and(Module::isEnabled('Child'))->toBeFalse();

    Event::assertDispatched(ModuleDisabled::class, fn (ModuleDisabled $event): bool => $event->module === 'Parent');
    Event::assertDispatched(ModuleDisabled::class, fn (ModuleDisabled $event): bool => $event->module === 'Child');
});

it('throws when enabling module with unmet requirements', function (): void {
    createFakeModule('Needy', ['id' => 'needy-id', 'requiredModules' => ['missing-id']], false);

    expect(fn () => Module::enable('Needy'))->toThrow(Exception::class);
});

it('checks requirements are fulfilled', function (): void {
    createFakeModule('Dep', ['id' => 'dep-id'], true);
    createFakeModule('Needy', ['id' => 'needy-id', 'requiredModules' => ['dep-id']], false);

    expect(Module::isRequirementsFullFill('Needy'))->toBeTrue();
});

it('checks requirements are not fulfilled', function (): void {
    createFakeModule('Needy', ['id' => 'needy-id', 'requiredModules' => ['missing-id']], false);

    expect(Module::isRequirementsFullFill('Needy'))->toBeFalse();
});

it('returns module providers', function (): void {
    createFakeModule('ProviderMod', ['id' => 'provider-id'], true, [
        'App' . DIRECTORY_SEPARATOR . 'Providers',
    ]);

    $providerPath = Module::pathFor('ProviderMod', 'app') . DIRECTORY_SEPARATOR . 'Providers' . DIRECTORY_SEPARATOR . 'TestServiceProvider.php';
    File::ensureDirectoryExists(dirname($providerPath));
    File::put($providerPath, "<?php\nnamespace Modules\\ProviderMod\\App\\Providers;\nclass TestServiceProvider {}\n");

    expect(Module::providers())->toContain('Modules\\ProviderMod\\App\\Providers\\TestServiceProvider');
});

it('returns module seeders', function (): void {
    createFakeModule('SeederMod', ['id' => 'seeder-id'], true, [
        'Database' . DIRECTORY_SEPARATOR . 'Seeders',
    ]);
    createFakeModule('TenantOnlySeederMod', ['id' => 'tenant-seeder-id', 'availability' => 'tenant'], true, [
        'Database' . DIRECTORY_SEPARATOR . 'Seeders',
    ]);

    $seederPath = Module::pathFor('SeederMod', 'seeders') . DIRECTORY_SEPARATOR . 'DatabaseSeeder.php';
    File::ensureDirectoryExists(dirname($seederPath));
    File::put($seederPath, "<?php\nnamespace Modules\\SeederMod\\Database\\Seeders;\nclass DatabaseSeeder {}\n");

    $tenantSeederPath = Module::pathFor('TenantOnlySeederMod', 'seeders') . DIRECTORY_SEPARATOR . 'DatabaseSeeder.php';
    File::ensureDirectoryExists(dirname($tenantSeederPath));
    File::put($tenantSeederPath, "<?php\nnamespace Modules\\TenantOnlySeederMod\\Database\\Seeders;\nclass DatabaseSeeder {}\n");

    expect(Module::seeders())->toContain('Modules\\SeederMod\\Database\\Seeders\\DatabaseSeeder')
        ->not->toContain('Modules\\TenantOnlySeederMod\\Database\\Seeders\\DatabaseSeeder');
});

it('returns correct path for components', function (): void {
    expect(Module::forPath('components'))->toContain('App' . DIRECTORY_SEPARATOR . 'View' . DIRECTORY_SEPARATOR . 'Components')
        ->and(Module::forPath('migrations'))->toContain('Database' . DIRECTORY_SEPARATOR . 'Migrations')
        ->and(Module::forPath('views'))->toContain('Resources' . DIRECTORY_SEPARATOR . 'views')
        ->and(Module::forPath('unknown'))->toBe('');
});

it('checks app registration with server ignoring config overrides', function (): void {
    config(['core.url.server' => 'https://attacker.test']);

    Http::fake(fn () => Http::response(json_encode(['registered' => true]), 200, ['Content-Type' => 'application/json']));

    config(['app.id' => TEST_APP_ID]);
    createFakeModule('RegMod', ['id' => TEST_MODULE_ID, 'version' => '1.0.0'], true);

    $result = Module::isRegisterForApp('RegMod');

    expect($result)->toBeObject()
        ->and($result->registered)->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->url() === LicenseConfig::serverUrl() . '/api/module/is-registered-for-app');
});

it('returns null when registration server fails', function (): void {
    Http::fake(fn () => Http::response(null, 500));

    config(['app.id' => TEST_APP_ID]);
    createFakeModule('RegMod', ['id' => TEST_MODULE_ID], true);

    expect(Module::isRegisterForApp('RegMod'))->toBeNull();
});

it('returns null registration check for invalid module', function (): void {
    createFakeModule('InvalidReg', ['version' => '1.0.0'], true);

    expect(Module::isRegisterForApp('InvalidReg'))->toBeNull();
});

it('refuses to enable an unlicensed module without changing its marker', function (): void {
    createFakeModule('Reports', ['id' => '9a442a19-03bf-49fa-bdd9-0978766e81e6']);
    expect(fn () => Module::enable('Reports'))->toThrow(RuntimeException::class, 'valid license')
        ->and(Module::isEnabled('Reports'))->toBeFalse();
});

it('restores every enabled marker if a dependent disable listener fails', function (): void {
    createFakeModule('ParentModule', ['id' => TEST_SUBJECT], true);
    createFakeModule('ChildModule', ['id' => TEST_APP_ID, 'requiredModules' => [mb_strtoupper(TEST_SUBJECT)]], true);
    Module::assertRequirements();
    Event::listen(ModuleDisabled::class, static function (ModuleDisabled $event): void {
        throw_if($event->module === 'ParentModule', RuntimeException::class, 'listener failed');
    });
    expect(fn () => Module::disable('ParentModule'))->toThrow(RuntimeException::class, 'listener failed')
        ->and(Module::isEnabled('ParentModule'))->toBeTrue()
        ->and(Module::isEnabled('ChildModule'))->toBeTrue();
});

it('restores the disabled marker state on a failed enable listener', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'enable', 'status' => 'valid', 'is_module' => true, 'module_name' => 'EnableReports', 'last_checked_at' => now(),
    ]));
    Event::listen(ModuleEnabled::class, static function (): void {
        throw new RuntimeException('listener failed');
    });
    expect(fn () => Module::enable('EnableReports'))->toThrow(RuntimeException::class, 'listener failed')
        ->and(Module::isEnabled('EnableReports'))->toBeFalse();
});

it('leaves a module disabled when migration fails', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'migrate', 'status' => 'valid', 'is_module' => true, 'module_name' => 'MigrateReports', 'last_checked_at' => now(),
    ]));
    File::ensureDirectoryExists(Module::pathFor('MigrateReports', 'migrations'));
    Artisan::command('migrate {--path=} {--realpath} {--force}', fn (): int => 1);
    expect(fn () => Module::enable('MigrateReports'))->toThrow(RuntimeException::class, 'Migration failed')
        ->and(Module::isEnabled('MigrateReports'))->toBeFalse();
});

it('does not publish a state change when the enable marker cannot be written or removed', function (): void {
    Event::fake([ModuleEnabled::class, ModuleDisabled::class]);
    License::query()->create(signedAttributes([
        'key' => 'blocked', 'status' => 'valid', 'is_module' => true, 'module_name' => 'Blocked', 'last_checked_at' => now(),
    ]));
    $path = Module::path('Blocked', true, true);
    File::partialMock()->shouldReceive('put')->with($path, '')->once()->andReturn(false);
    expect(fn () => Module::enable('Blocked'))->toThrow(RuntimeException::class)
        ->and(Module::isEnabled('Blocked'))->toBeFalse();
    Module::disable('Blocked');
    touch($path);
    Module::enable('Blocked');
    File::shouldReceive('delete')->with($path)->once()->andReturn(false);
    expect(fn () => Module::disable('Blocked'))->toThrow(RuntimeException::class)
        ->and(Module::isEnabled('Blocked'))->toBeTrue();
    Event::assertNotDispatched(ModuleEnabled::class);
    Event::assertNotDispatched(ModuleDisabled::class);
});

it('rejects explicitly malformed availability without treating it as a legacy module', function (mixed $availability): void {
    createFakeModule('Malformed', ['id' => TEST_MODULE_ID, 'availability' => $availability], true);
    expect(Module::isValid('Malformed'))->toBeFalse()
        ->and(Module::supportsContext('Malformed', false))->toBeFalse()
        ->and(Module::supportsContext('Malformed', true))->toBeFalse()
        ->and(fn () => Module::assertReady('Malformed'))->toThrow(Exception::class, __('core::module.requirements_not_fulfilled', ['module' => 'Malformed']));
})->with([[null], ['unknown'], [false]]);
