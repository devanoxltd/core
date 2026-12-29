<?php

declare(strict_types=1);

namespace Devanox\Core\Traits\Modules;

use Closure;
use Devanox\Core\Providers\CoreServiceProvider;
use Devanox\Core\Support\Module;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use ReflectionClass;
use RuntimeException;

use function Devanox\Core\Helpers\tenant;

/**
 * This trait is used to register all the necessary components of a module.
 * It is used in the service provider of the module.
 *
 * @phpstan-ignore trait.unused
 */
trait Provider
{
    /** @var list<Event> */
    private array $tenantCommandSchedules = [];

    /**
     * Get the name of the module from the calling class.
     */
    public static function name(): string
    {
        return (string) str(static::class)->replace('Modules\\', '')->before('\\');
    }

    /**
     * Get the kebab-cased name of the module.
     */
    public static function nameLower(): string
    {
        return Module::prefix(self::name());
    }

    /**
     * Get the current directory path of the calling class.
     */
    public static function currentPath(): string
    {
        $reflection = new ReflectionClass(static::class);

        return dirname($reflection->getFileName());
    }

    /**
     * Register the database migrations for the module.
     */
    protected function registerDatabase(): void
    {
        $migrationPath = Module::pathFor(self::name(), 'migrations');

        if (is_dir($migrationPath)) {
            $this->loadMigrationsFrom($migrationPath);
        }
    }

    /**
     * Register and merge the configuration files for the module.
     */
    protected function registerConfig(): void
    {
        $configPath = Module::pathFor(self::name(), 'config') . DIRECTORY_SEPARATOR . 'config.php';

        if (file_exists($configPath)) {
            $this->mergeConfigFrom($configPath, self::nameLower());
        }

        config([
            self::nameLower() . '.name' => self::name(),
            self::nameLower() . '.name_lower' => self::nameLower(),
            self::nameLower() . '.path' => Module::path(self::name()),
        ]);
    }

    /**
     * Register the views for the module.
     */
    protected function registerViews(): void
    {
        $viewPath = Module::pathFor(self::name(), 'views');

        if (is_dir($viewPath)) {
            $this->loadViewsFrom($viewPath, self::nameLower());
        }
    }

    /**
     * Register the translations for the module.
     */
    protected function registerTranslations(): void
    {
        $translationPath = Module::pathFor(self::name(), 'lang');

        if (is_dir($translationPath)) {
            $this->loadTranslationsFrom($translationPath, self::nameLower());
            $this->loadJsonTranslationsFrom($translationPath);
        }
    }

    /**
     * Register the Blade components for the module.
     */
    protected function registerComponents(): void
    {
        $componentPath = Module::pathFor(self::name(), 'components');

        if (is_dir($componentPath)) {
            Blade::componentNamespace('Modules\\' . self::name() . '\\App\\View\\Components', self::nameLower());
        }

        $anonymousComponentPath = Module::pathFor(self::name(), 'components-view');

        if (is_dir($anonymousComponentPath)) {
            Blade::anonymousComponentPath($anonymousComponentPath, self::nameLower());
        }
    }

    /**
     * Register console commands for the module.
     */
    protected function registerCommands(): void
    {
        if (property_exists($this, 'commands') && is_array($this->commands)) {
            foreach ($this->commands as $command) {
                if (! is_string($command) || ! str_starts_with($command, 'Modules\\')) {
                    continue;
                }

                $method = method_exists($command, 'handle') ? 'handle' : '__invoke';
                $this->app->bindMethod($command . '@' . $method, static function (object $instance, Container $container) use ($method): mixed {
                    if (! Module::supportsContext(self::name(), tenant() instanceof \Devanox\Core\Contracts\Models\Tenant)) {
                        return Command::FAILURE;
                    }

                    CoreServiceProvider::ensureModuleLicense($instance::class);

                    return $container->call(Closure::fromCallable([$instance, $method]));
                });
            }

            $this->commands($this->commands);
        }
    }

    /** Schedule operational work in each eligible tenant or once on the standalone installation. */
    protected function scheduleTenantCommand(string $command): Event
    {
        $schedule = $this->app->make(Schedule::class);

        if (! config('tenancy.enabled', false)) {
            return $schedule->command($command);
        }

        $event = $schedule->command('tenant', [$command, '--module' => self::name()]);
        $this->tenantCommandSchedules[] = $event;

        return $event;
    }

    /**
     * Register command schedules for the module.
     * To be implemented by the service provider.
     */
    protected function registerCommandSchedules(): void
    {
        // declare this method in the service provider
        // following is an example of how to register a schedule
        // $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);
        // $schedule->command('inspire')->everyMinute();
    }

    /**
     * Register Livewire components and their views for the module.
     */
    protected function registerLivewireComponents(): void
    {
        $classDirectory = Module::pathFor(self::name(), 'livewire');
        $viewDirectory = Module::pathFor(self::name(), 'views') . DIRECTORY_SEPARATOR . 'livewire';

        if (is_dir($classDirectory)) {
            Livewire::addNamespace(
                namespace: self::nameLower(),
                classNamespace: 'Modules\\' . self::name() . '\\App\\Livewire',
                classPath: $classDirectory,
                classViewPath: $viewDirectory,
            );
        }

        if (is_dir($viewDirectory)) {
            Livewire::addNamespace(
                namespace: self::nameLower(),
                viewPath: $viewDirectory,
            );
        }
    }

    /**
     * Boot and register all module components within the application lifecycle.
     */
    protected function registerAll(): void
    {
        $this->registerConfig();
        $this->registerCommands(); // Register commands and schedules

        $this->booting(function (): void {
            $this->registerDatabase();
            $this->registerViews();
            $this->registerTranslations();
            $this->registerComponents();
            $this->registerLivewireComponents();
        });

        $this->booted(function (): void {
            $schedule = $this->app->make(Schedule::class);
            $before = count($schedule->events());
            $this->registerCommandSchedules();

            foreach (array_slice($schedule->events(), $before) as $event) {
                if (in_array($event, $this->tenantCommandSchedules, true)) {
                    // The dispatcher checks entitlement after entering each tenant. The command still enforces its license.
                    $event->when(static fn (): bool => ! tenant() instanceof \Devanox\Core\Contracts\Models\Tenant && Module::isEnabled(self::name()) && Module::supportsContext(self::name(), true));

                    continue;
                }

                $event->when(static function (): bool {
                    try {
                        CoreServiceProvider::ensureModuleLicense(static::class);

                        return true;
                    } catch (RuntimeException) {
                        return false;
                    }
                });
            }
        });
    }
}
