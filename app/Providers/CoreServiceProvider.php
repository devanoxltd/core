<?php

declare(strict_types=1);

namespace Devanox\Core\Providers;

use Composer\InstalledVersions;
use Devanox\Core\Console\Commands\CleanUp;
use Devanox\Core\Console\Commands\LicenseCheck;
use Devanox\Core\Console\Commands\MigrateCheck;
use Devanox\Core\Console\Commands\Module\AllList;
use Devanox\Core\Console\Commands\Module\Disable;
use Devanox\Core\Console\Commands\Module\Enable;
use Devanox\Core\Console\Commands\Module\Migrate;
use Devanox\Core\Console\Commands\TenantCommand;
use Devanox\Core\Console\Commands\TenantCreateDatabaseCommand;
use Devanox\Core\Console\Commands\TenantInstallCommand;
use Devanox\Core\Console\Commands\TenantQueueManageCommand;
use Devanox\Core\Console\Commands\TenantQueueWorkCommand;
use Devanox\Core\Contracts\Models\Tenant;
use Devanox\Core\Core;
use Devanox\Core\Events\Tenant\Created as TenantCreatedEvent;
use Devanox\Core\Events\Tenant\DatabaseCreated as TenantDatabaseCreatedEvent;
use Devanox\Core\Http\Middleware\InstallApp;
use Devanox\Core\Http\Middleware\License;
use Devanox\Core\Http\Middleware\PreventAccessFromCentralDomains;
use Devanox\Core\Listeners\Tenant\Created as TenantCreatedListener;
use Devanox\Core\Listeners\Tenant\DatabaseCreated as TenantDatabaseCreatedListener;
use Devanox\Core\Support\Module;
use Devanox\Core\Support\Tenancy;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use ReflectionFunction;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\isLicenseValid;
use function Devanox\Core\Helpers\tenancy;
use function Devanox\Core\Helpers\tenant;

final class CoreServiceProvider extends ServiceProvider
{
    private ?ConsoleApplication $artisan = null;

    private string $packageNameLower = 'core';

    public static function ensureModuleLicense(string $class): void
    {
        $module = str_starts_with($class, 'Modules\\') ? explode('\\', $class, 3)[1] : null;

        if ($module !== null && (($module === 'License' && tenant() instanceof Tenant) || ! Module::isAvailable($module))) {
            throw new RuntimeException(__('core::module.unavailable', ['module' => $module]));
        }

        if (! isAppInstalled() || app()->runningUnitTests()) {
            return;
        }

        if (str_starts_with($class, 'App\\Jobs\\') || str_starts_with($class, 'App\\Imports\\')) {
            if (! isLicenseValid()) {
                throw new RuntimeException(__('core::install.not_activated'));
            }

            return;
        }

        if ($module !== null && ! Module::hasRuntimeLicense($module)) {
            throw new RuntimeException(__('core::module.commands.enable.invalid_license', ['module' => $module]));
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->register(RouteServiceProvider::class);

        $this->mergeConfigFrom(__DIR__ . '/../../config/core.php', $this->packageNameLower);
        $this->mergeConfigFrom(__DIR__ . '/../../config/tenancy.php', 'tenancy');
        $this->loadTranslationsFrom(__DIR__ . '/../../lang', $this->packageNameLower);

        Module::assertUniqueIds();

        $this->app->singletonIf(Tenancy::class);
        $this->app->singleton(Core::class);
        $this->app->register(TenantQueueServiceProvider::class);

        AboutCommand::add('Core', function (): array {
            /** @var array<int, string> $domains */
            $domains = config('tenancy.central_domains', []);

            return [
                'Version' => InstalledVersions::getPrettyVersion('devanoxltd/core'),
                'Tenant' => $this->isTenancyEnabled() ? 'Enabled' : 'Disabled',
                'Central Domains' => $this->isTenancyEnabled() ? implode(', ', $domains) ?: 'None' : 'N/A',
            ];
        });

        if (Module::missingRequirements() === []) {
            $this->registerModuleProviders();
        } elseif ($this->app->isBooted()) {
            $this->resolveMissingRequirements();
        } else {
            // Disabling needs the deferred cache service and registered event listeners.
            $this->booting($this->resolveMissingRequirements(...));
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->setupTenancy();
        $this->registerMiddleware();
        $this->loads();
        $this->publishFiles();

        $this->registerCommands();

        $this->booted(function (): void {
            $this->registerCommandSchedules();
        });

        $this->registerEventListeners();
    }

    private function resolveMissingRequirements(): void
    {
        if ($this->app->runningInConsole() && new ArgvInput()->hasParameterOption('--pretend', true)) {
            Module::assertRequirements();
        }

        tenancy()->run(null, Module::disableModulesWithMissingRequirements(...));

        $this->registerModuleProviders();
    }

    private function registerModuleProviders(): void
    {
        foreach (Module::providers() as $provider) {
            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }

    private function registerMiddleware(): void
    {
        $middlewares = [
            InstallApp::class,
            License::class,
        ];

        $this->callAfterResolving(Kernel::class, function (Kernel $kernel) use ($middlewares): void {
            /** @var HttpKernel $httpKernel */
            $httpKernel = $kernel;

            foreach ($middlewares as $middleware) {
                $httpKernel->pushMiddleware($middleware);
            }
        });
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                AllList::class,
                Disable::class,
                Enable::class,
                Migrate::class,
                CleanUp::class,
                MigrateCheck::class,
                LicenseCheck::class,
                TenantInstallCommand::class,
                TenantQueueManageCommand::class,
                TenantQueueWorkCommand::class,
            ]);

            if ($this->isTenancyEnabled()) {
                $this->commands([
                    TenantCommand::class,
                    TenantCreateDatabaseCommand::class,
                ]);
            }
        }
    }

    private function registerCommandSchedules(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $schedule = $this->app->make(Schedule::class);
        $schedule->command('devanox:license-check')
            ->timezone('UTC')
            ->hourly()
            ->withoutOverlapping(60)
            ->environments(['production', 'staging', 'local'])
            ->runInBackground();
    }

    private function loads(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../../routes/core.php');

        $this->loadViewsFrom(__DIR__ . '/../../resources/views', $this->packageNameLower);

        $this->loadJsonTranslationsFrom(__DIR__ . '/../../lang');

        if (! tenant() instanceof Tenant) {
            $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        }

        $this->registerComponents();
        $this->registerLivewireComponents();
    }

    private function publishFiles(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__ . '/../../config/core.php' => config_path($this->packageNameLower . '.php'),
        ], [$this->packageNameLower, $this->packageNameLower . '-config']);

        $this->publishes([
            __DIR__ . '/../../resources/views' => resource_path('views/vendor/' . $this->packageNameLower),
        ], [$this->packageNameLower, $this->packageNameLower . '-views']);

        $this->publishes([
            __DIR__ . '/../../lang' => $this->app->langPath('vendor/' . $this->packageNameLower),
        ], [$this->packageNameLower, $this->packageNameLower . '-lang']);

        // If any assets are present in the package's public directory, publish them to the application's public directory
        // $this->publishes([
        //     __DIR__ . '/../../public' => public_path('vendor/' . $this->packageNameLower),
        // ], [$this->packageNameLower, $this->packageNameLower . '-assets']);

        $this->publishesMigrations(
            $this->getMigrationsToPublish(__DIR__ . '/../../database/migrations/publishable'),
            [$this->packageNameLower, $this->packageNameLower . '-migrations'],
        );

        // Publish the tenancy configuration and migrations
        $this->publishes([
            __DIR__ . '/../../config/tenancy.php' => config_path('tenancy.php'),
        ], [$this->packageNameLower, 'tenancy-config']);

        $this->publishesMigrations(
            $this->getMigrationsToPublish(__DIR__ . '/../../database/migrations/tenancy'),
            [$this->packageNameLower, 'tenancy-migrations'],
        );
    }

    /**
     * Get the migrations that have not yet been published.
     *
     * @return array<string, string>
     */
    private function getMigrationsToPublish(string $directory): array
    {
        $paths = [];

        $files = glob($directory . '/*.php');

        foreach ($files ?: [] as $file) {
            $filename = basename($file);

            // Strip the timestamp to get the base migration name
            $migrationName = preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $filename);

            // Check if any file in the migrations directory ends with this name
            $existing = glob(database_path('migrations/*_' . $migrationName));

            if ($existing === [] || $existing === false) {
                $paths[$file] = database_path('migrations/' . $filename);
            }
        }

        return $paths;
    }

    private function registerComponents(): void
    {
        $componentPath = __DIR__ . '/../View/Components';

        if (is_dir($componentPath)) {
            Blade::componentNamespace('Devanox\\Core\\View\\Components', $this->packageNameLower);
        }

        $anonymousComponentPath = __DIR__ . '/../../resources/views/components';

        if (is_dir($anonymousComponentPath)) {
            Blade::anonymousComponentPath($anonymousComponentPath, $this->packageNameLower);
        }
    }

    private function registerLivewireComponents(): void
    {
        Livewire::addPersistentMiddleware([License::class]);
        Livewire::listen('dehydrate', static function (mixed $component, ComponentContext $context): void {
            $context->addMemo('tenant_context', tenant()?->getKey());
        });
        Livewire::listen('snapshot-verified', static function (array $snapshot): void {
            abort_unless(data_get($snapshot, 'memo.tenant_context') === tenant()?->getKey(), 404);

            $name = data_get($snapshot, 'memo.name');

            if (is_string($name) && str_contains($name, '::')) {
                $prefix = explode('::', $name, 2)[0];
                $package = Module::get()->firstWhere('prefix', $prefix);

                if ($package !== null) {
                    abort_unless(Module::isAvailable($package->name), 404);

                    if (! app()->runningUnitTests() && isAppInstalled() && ! request()->attributes->get(License::ACTIVATION_ONLY)) {
                        abort_unless(Module::hasRuntimeLicense($package->name), 403,
                            __('core::module.commands.enable.invalid_license', ['module' => $package->name]));
                    }
                }
            }

            if (in_array(data_get($snapshot, 'memo.name'), ['core::install', 'core::requirements', 'core::permissions', 'core::database', 'core::migrations', 'core::admin-account'], true)) {
                abort_unless(! isAppInstalled() && License::isCentral(request()), 404);
            }

            if (data_get($snapshot, 'memo.name') === 'core::license') {
                abort_unless(License::isCentral(request()), 404);
            }

            if (request()->attributes->get(License::ACTIVATION_ONLY)) {
                $settings = data_get($snapshot, 'memo.name') === 'license::settings'
                    && data_get($snapshot, 'memo.path') === 'license/settings' && License::canRecoverIssuer(request());
                abort_unless($settings || data_get($snapshot, 'memo.name') === 'core::license', 403);
            }
        });

        $classDirectory = __DIR__ . '/../Livewire';
        $viewDirectory = __DIR__ . '/../../resources/views/livewire';

        if (is_dir($classDirectory)) {
            Livewire::addNamespace(
                namespace: $this->packageNameLower,
                classNamespace: 'Devanox\\Core\\Livewire',
                classPath: $classDirectory,
                classViewPath: $viewDirectory,
            );
        }

        if (is_dir($viewDirectory)) {
            Livewire::addNamespace(
                namespace: $this->packageNameLower,
                viewPath: $viewDirectory,
            );
        }
    }

    private function registerEventListeners(): void
    {
        Event::listen(ArtisanStarting::class, function (ArtisanStarting $event): void {
            $this->artisan = $event->artisan;
        });

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($this->artisan?->has($event->command)) {
                self::ensureModuleLicense($this->artisan->get($event->command)::class);
            }
        });

        Queue::createPayloadUsing(static function (mixed $connection, mixed $queue, array $payload): array {
            $context = ['tenant_context' => tenant()?->getKey()];
            $job = is_array($payload['data'] ?? null) ? $payload['data']['command'] ?? null : null;

            if ($job instanceof CallQueuedClosure) {
                $reflection = new ReflectionFunction($job->closure->getClosure());
                $source = $reflection->getFileName();
                $root = base_path(config()->string('core.module_path', 'modules')) . DIRECTORY_SEPARATOR;

                if (is_string($source) && str_starts_with($source, $root)) {
                    return [...$context, 'module_origin' => 'Modules\\' . explode(DIRECTORY_SEPARATOR, mb_substr($source, mb_strlen($root)))[0]];
                }

                return [...$context, 'module_origin' => $reflection->getNamespaceName()];
            }

            return $context;
        });

        Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
            $payload = $event->job->payload();

            if (array_key_exists('tenant_context', $payload) && $payload['tenant_context'] !== tenant()?->getKey()) {
                throw new RuntimeException(__('core::tenancy.exceptions.context_mismatch'));
            }

            foreach (array_unique(array_filter([$event->job->resolveQueuedJobClass(), $payload['displayName'] ?? '', $payload['module_origin'] ?? ''], is_string(...))) as $class) {
                self::ensureModuleLicense($class);
            }
        });

        if (! $this->isTenancyEnabled()) {
            return;
        }

        Event::listen(
            TenantCreatedEvent::class,
            TenantCreatedListener::class,
        );

        Event::listen(
            TenantDatabaseCreatedEvent::class,
            TenantDatabaseCreatedListener::class,
        );
    }

    private function isTenancyEnabled(): bool
    {
        return config('tenancy.enabled', false) === true;
    }

    private function setupTenancy(): void
    {
        if (! $this->isTenancyEnabled()) {
            return;
        }

        $this->app->make(Tenancy::class)->initializeTenant();
        $tenancyMiddleware = [
            // Even higher priority than the initialization middleware
            PreventAccessFromCentralDomains::class,
        ];

        $this->callAfterResolving(Kernel::class, function (Kernel $kernel) use ($tenancyMiddleware): void {
            /** @var HttpKernel $httpKernel */
            $httpKernel = $kernel;

            foreach (array_reverse($tenancyMiddleware) as $middleware) {
                $httpKernel->prependToMiddlewarePriority($middleware);
            }
        });
    }
}
