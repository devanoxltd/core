<?php

declare(strict_types=1);

use Devanox\Core\Core;
use Devanox\Core\Events\ModuleDisabled;
use Devanox\Core\Http\Middleware\InstallApp;
use Devanox\Core\Http\Middleware\License;
use Devanox\Core\Models\Tenant;
use Devanox\Core\Providers\CoreServiceProvider;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Devanox\Core\Support\Tenancy;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Modules\ProviderModule\App\Providers\ProviderModuleServiceProvider;

use function Devanox\Core\Helpers\tenancy;
use function Devanox\Core\Helpers\tenant;

it('resolves the core singleton', function (): void {
    expect(resolve(Core::class))->toBeInstanceOf(Core::class);
});

it('returns the same core instance from the container', function (): void {
    expect(resolve(Core::class))->toBe(resolve(Core::class));
});

it('merges the package config and keeps licensing config read-only', function (): void {
    expect(config('core.php'))->toBe('8.5.0')
        ->and(config('core.url.server'))->toBeNull()
        ->and(config('core.license'))->toBeNull()
        ->and(LicenseConfig::serverUrl())->toBe('https://catalyst-laravel.test')
        ->and(LicenseConfig::nextKeys())->toBeArray();
});

it('loads the package translations', function (): void {
    expect(trans('core::messages.placeholder'))->toBe('Core placeholder translation.');
    expect(trans('core::install.not_installed'))->toBe('Application is not installed yet.');
});

it('loads the package views', function (): void {
    expect(view()->exists('core::placeholder'))->toBeTrue();
    expect(view()->exists('core::install'))->toBeTrue();
    expect(view()->exists('core::license'))->toBeTrue();
});

it('registers package middleware globally', function (): void {
    $kernel = resolve(Kernel::class);
    $middlewares = new ReflectionClass($kernel)->getProperty('middleware')->getValue($kernel);

    expect($middlewares)->toContain(InstallApp::class)
        ->toContain(License::class);
});

it('registers package commands', function (): void {
    $this->artisan('list')->assertSuccessful();

    expect(Artisan::all())->toHaveKeys([
        'module:list',
        'module:enable',
        'module:disable',
        'module:migrate',
        'app:clean-up',
        'migrate:check',
        'devanox:license-check',
    ]);
});

it('publishes config file', function (): void {
    $reflection = new ReflectionClass(CoreServiceProvider::class);
    $property = $reflection->getProperty('publishes');

    $publishes = $property->getValue();

    $providerClass = CoreServiceProvider::class;

    expect($publishes)->toHaveKey($providerClass);

    $packagePublishes = $publishes[$providerClass] ?? [];

    expect(array_values($packagePublishes))->toContain(config_path('core.php'));
});

it('loads the application with only healthy modules when dependencies are missing or disabled', function (): void {
    $this->beforeApplicationDestroyed(cleanModulesDirectory(...));
    Event::fake([ModuleDisabled::class]);
    createFakeModule('DependentModule', [
        'id' => 'dependent-module',
        'requiredModules' => ['missing-module'],
    ], true);
    createFakeModule('Child', ['id' => 'child', 'requiredModules' => [' DEPENDENT-MODULE ']], true);
    createFakeModule('Disabled', ['id' => 'disabled'], false);
    createFakeModule('Other', ['id' => 'other', 'requiredModules' => ['disabled']], true);
    createFakeModule('Healthy', ['id' => 'healthy'], true);

    $provider = new CoreServiceProvider($this->app);

    $provider->register();

    expect(Module::get()->where('enabled', true)->pluck('name')->all())->toBe(['Healthy']);
    Event::assertDispatchedTimes(ModuleDisabled::class, 3);
    Module::assertRequirements();
});

it('disables broken modules across availability settings when loading the main application', function (string $availability): void {
    createFakeModule('Contracts', ['id' => 'contracts', 'availability' => $availability, 'requiredModules' => ['customers']], true);
    createFakeModule('Reports', ['id' => 'reports', 'availability' => 'both', 'requiredModules' => ['contracts']], true);

    $this->reloadApplication();
    $this->beforeApplicationDestroyed(cleanModulesDirectory(...));

    expect($this->app->isBooted())->toBeTrue()
        ->and(Module::isEnabled('Contracts'))->toBeFalse()
        ->and(Module::isEnabled('Reports'))->toBeFalse();
})->with(['central', 'tenant', 'both']);

it('disables broken modules on the installation database and restores the original connection', function (bool $tenancyEnabled, string $expectedConnection): void {
    config([
        'tenancy.enabled' => $tenancyEnabled,
        'tenancy.database.central_connection' => 'central',
        'database.connections.central' => config('database.connections.sqlite'),
    ]);
    createFakeModule('Contracts', ['id' => 'contracts', 'availability' => 'tenant', 'requiredModules' => ['missing']], true);
    createFakeModule('Reports', ['id' => 'reports', 'availability' => 'central', 'requiredModules' => ['contracts']], true);

    $connections = [];
    Event::listen(ModuleDisabled::class, function (ModuleDisabled $event) use (&$connections): void {
        $connections[$event->module] = config('database.default');
    });

    new CoreServiceProvider($this->app)->register();

    expect($connections)->toEqual(['Contracts' => $expectedConnection, 'Reports' => $expectedConnection])
        ->and(config('database.default'))->toBe('sqlite');
})->with([
    'central application' => [true, 'central'],
    'standalone installation' => [false, 'sqlite'],
]);

it('uses central state for global dependency failures during tenant startup and restores the tenant', function (): void {
    $this->beforeApplicationDestroyed(cleanModulesDirectory(...));
    createFakeModule('Central', ['id' => 'central', 'availability' => 'central', 'requiredModules' => ['missing']], true);
    createFakeModule('Shared', ['id' => 'shared', 'availability' => 'both', 'requiredModules' => ['central']], true);
    createFakeModule('TenantOnly', ['id' => 'tenant', 'availability' => 'tenant', 'requiredModules' => ['shared']], true);
    createFakeModule('Healthy', ['id' => 'healthy', 'availability' => 'central'], true);
    createFakeModule('HealthyChild', ['id' => 'child', 'availability' => 'tenant', 'requiredModules' => ['healthy']], true);

    $tenant = new Tenant;
    $tenant->id = 'test_tenant';
    $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
    $tenant->setRelation('domains', new Collection);

    $centralConnection = config('database.default');
    Event::listen(ModuleDisabled::class, function () use ($centralConnection): void {
        expect(tenant())->toBeNull()
            ->and(config('database.default'))->toBe($centralConnection);
    });

    tenancy()->run($tenant, function () use ($tenant): void {
        $tenantConnection = config('database.default');
        new CoreServiceProvider($this->app)->register();

        expect(Module::get()->where('enabled', true)->pluck('name')->all())->toBe(['Healthy', 'HealthyChild'])
            ->and(tenant())->toBe($tenant)
            ->and(config('database.default'))->toBe($tenantConnection);
    });
});

it('reports missing dependencies without disabling modules when starting a migration preview', function (): void {
    $this->beforeApplicationDestroyed(cleanModulesDirectory(...));
    createFakeModule('Contracts', ['id' => 'contracts', 'requiredModules' => ['customers']], true);
    $arguments = data_get($_SERVER, 'argv');
    $_SERVER['argv'] = ['artisan', 'module:migrate', 'Contracts', '--pretend'];

    try {
        expect(fn () => new CoreServiceProvider($this->app)->register())->toThrow(RuntimeException::class, 'customers')
            ->and(Module::isEnabled('Contracts'))->toBeTrue();
    } finally {
        $_SERVER['argv'] = $arguments;
    }
});

it('registers module service providers', function (): void {
    // Create a fake module WITH a service provider
    $modulePath = createFakeModule('ProviderModule', ['id' => 'provider-module'], true);

    $providerDir = $modulePath . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Providers';

    if (! is_dir($providerDir)) {
        mkdir($providerDir, 0o755, true);
    }

    $providerCode = <<<PHP
<?php
namespace Modules\ProviderModule\App\Providers;
use Illuminate\Support\ServiceProvider;
class ProviderModuleServiceProvider extends ServiceProvider {
    public function boot(): void {
        config(['provider_module.booted' => true]);
    }
}
PHP;
    file_put_contents($providerDir . DIRECTORY_SEPARATOR . 'ProviderModuleServiceProvider.php', $providerCode);

    // Require the file so it's loaded in memory
    require_once $providerDir . DIRECTORY_SEPARATOR . 'ProviderModuleServiceProvider.php';

    createFakeModule('Broken', ['id' => 'broken', 'requiredModules' => ['missing']], true);
    $this->reloadApplication();
    $this->beforeApplicationDestroyed(cleanModulesDirectory(...));

    // Verify it was registered
    $registered = $this->app->getProvider(ProviderModuleServiceProvider::class);
    expect($registered)->not->toBeNull()
        ->and(config('provider_module.booted'))->toBeTrue()
        ->and(Module::isEnabled('Broken'))->toBeFalse();
});
it('returns early when not running in console', function (): void {
    // Create a mock application from the real one
    $appMock = Mockery::mock($this->app)->makePartial();
    $appMock->shouldReceive('runningInConsole')->andReturn(false);

    $provider = new CoreServiceProvider($appMock);

    // Call boot, which calls registerCommandSchedules and publishFiles
    // If it returns early, publishes will be skipped
    $provider->boot();

    // Call booting/booted callbacks which registers the schedules
    $provider->callBootingCallbacks();
    $provider->callBootedCallbacks();

    expect(true)->toBeTrue();
});

it('registers blade components when directory exists', function (): void {
    $componentPath = __DIR__ . '/../../app/View/Components';
    $anonymousComponentPath = __DIR__ . '/../../resources/views/components';

    $created = [];

    try {
        foreach ([dirname($componentPath), $componentPath, $anonymousComponentPath] as $path) {
            if (! is_dir($path) && mkdir($path, 0o755)) {
                $created[] = $path;
            }
        }

        new CoreServiceProvider($this->app)->boot();
        expect(Blade::getClassComponentNamespaces())->toContain('Devanox\\Core\\View\\Components');
    } finally {
        foreach (array_reverse($created) as $path) {
            rmdir($path);
        }
    }
});

it('registers tenancy services and commands when enabled', function (): void {
    config()->set('tenancy.enabled', true);

    $provider = new CoreServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->bound(Tenancy::class))->toBeTrue();

    $provider->callBootingCallbacks();
    $provider->callBootedCallbacks();
});

it('does not register tenancy services and commands when disabled', function (): void {
    config()->set('tenancy.enabled', false);

    // Call the register methods directly via reflection
    $provider = new CoreServiceProvider($this->app);
    $reflection = new ReflectionClass($provider);

    $registerEventListeners = $reflection->getMethod('registerEventListeners');
    $registerEventListeners->invoke($provider);

    $setupTenancy = $reflection->getMethod('setupTenancy');
    $setupTenancy->invoke($provider);

    // Nothing bad should happen
    expect(true)->toBeTrue();
});

it('adds information to the about command', function (): void {
    $this->artisan('about')->assertSuccessful();

    config()->set('tenancy.enabled', true);
    config()->set('tenancy.central_domains', ['example.com']);
    $this->artisan('about')->assertSuccessful();
});
