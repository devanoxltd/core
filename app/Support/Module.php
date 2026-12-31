<?php

declare(strict_types=1);

namespace Devanox\Core\Support;

use Closure;
use Devanox\Core\Contracts\Models\Tenant;
use Devanox\Core\Events\ModuleDisabled;
use Devanox\Core\Events\ModuleEnabled;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\isLicenseValid;
use function Devanox\Core\Helpers\tenant;

final class Module
{
    public const string MODULES_PATH = 'modules';

    public const array AVAILABILITIES = ['central', 'tenant', 'both'];

    public const string ENABLE_FILE = 'enable';

    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $configCache = [];

    /**
     * @var Collection<int, stdClass&object{id: ?string, name: string, prefix: string, enabled: bool, path: string, namespace: string, config: object{requiredModules?: array<int, string>}, is_valid: bool}>|null
     */
    private static ?Collection $modulesCache = null;

    public static function clearCache(): void
    {
        self::$configCache = [];
        self::$modulesCache = null;
    }

    public static function path(string $module, bool $fullPath = false, bool $enable = false): string
    {
        $base = Config::string('core.module_path', self::MODULES_PATH);
        $path = $base . DIRECTORY_SEPARATOR . $module;

        if ($enable) {
            $path .= DIRECTORY_SEPARATOR . self::ENABLE_FILE;
        }

        if ($fullPath) {
            return base_path($path);
        }

        return $path;
    }

    /**
     * @return array <string>
     */
    public static function providers(): array
    {
        $providers = [];

        $modules = self::get()->where('enabled', true);

        foreach ($modules as $module) {
            $providerPath = self::pathFor($module->name, 'app') . DIRECTORY_SEPARATOR . 'Providers';
            $providerFiles = glob($providerPath . DIRECTORY_SEPARATOR . '*ServiceProvider.php') ?: [];

            foreach ($providerFiles as $providerFile) {
                $provider = basename($providerFile, '.php');
                $providers[] = self::namespace($module->name) . ('\\App\\Providers\\' . $provider);
            }
        }

        return $providers;
    }

    /**
     * @return array<string>
     */
    public static function all(): array
    {
        $modules = glob(base_path(Config::string('core.module_path', self::MODULES_PATH) . DIRECTORY_SEPARATOR . '*'), GLOB_ONLYDIR) ?: [];

        return array_map(basename(...), $modules);
    }

    /**
     * @return array<string, mixed>
     */
    public static function config(string $module, ?string $path = null): array
    {
        $cacheKey = $module . '_' . ($path ?? 'default');

        if (isset(self::$configCache[$cacheKey])) {
            return self::$configCache[$cacheKey];
        }

        $path = $path ? $path . DIRECTORY_SEPARATOR . $module : self::path($module, true);

        if (! file_exists($path)) {
            return [];
        }

        $configFile = $path . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'config.php';

        if (! file_exists($configFile)) {
            return [];
        }

        $config = include $configFile;

        /** @var array<string, mixed> $configArray */
        $configArray = is_array($config) ? $config : [];
        self::$configCache[$cacheKey] = $configArray;

        return self::$configCache[$cacheKey];
    }

    public static function isValid(string $module, ?string $path = null): bool
    {
        $config = self::config($module, $path);
        $id = $config['id'] ?? null;

        return is_string($id) && Str::isUuid($id)
            && self::availability($config) !== null;
    }

    public static function assertUniqueIds(): void
    {
        $seen = [];

        foreach (self::get()->where('enabled', true) as $module) {
            $id = self::assertIdAvailable($module->name, $module->id, $seen);

            if ($id !== null) {
                $seen[$id] = $module->name;
            }
        }
    }

    public static function assertRequirements(): void
    {
        foreach (self::missingRequirements() as $module => $missingId) {
            throw new RuntimeException(__('core::module.commands.migrate.unavailable_dependency', [
                'module' => $module,
                'required' => $missingId,
            ]));
        }
    }

    public static function disableModulesWithMissingRequirements(): void
    {
        foreach (self::missingRequirements() as $module => $missingId) {
            self::disable($module);

            Log::notice(__('core::module.missing_required', [
                'module' => $module,
                'required' => $missingId,
            ]));
        }
    }

    /** @return array<string, string> First missing dependency ID per enabled module. */
    public static function missingRequirements(): array
    {
        $modules = self::get()->where('enabled', true);

        /** @var array<int, string> $moduleIds */
        $moduleIds = $modules->pluck('id')->filter()->toArray();
        $enabledIds = array_map(self::normalizeId(...), $moduleIds);
        $missing = [];

        foreach ($modules as $module) {
            foreach ($module->config->requiredModules ?? [] as $requiredId) {
                $id = self::normalizeId($requiredId);

                if ($id === null || ! in_array($id, $enabledIds, true)) {
                    $missing[$module->name] = $id ?? '';

                    break;
                }
            }
        }

        return $missing;
    }

    public static function exist(string $module): bool
    {
        return is_dir(self::path($module, true));
    }

    public static function isEnabled(string $module): bool
    {
        return is_file(self::path($module, true, true));
    }

    public static function supportsContext(string $module, bool $tenantContext): bool
    {
        return match (self::availability(self::config($module))) {
            'central' => ! $tenantContext,
            'tenant' => $tenantContext || ! config('tenancy.enabled', false),
            'both' => true,
            default => false,
        };
    }

    /** @param Closure(string): bool $resolver */
    public static function resolveAvailabilityUsing(Closure $resolver): void
    {
        app()->instance(self::class . '.availability', $resolver);
    }

    /**
     * Check installation licensing independently of tenant assignments and user permissions.
     */
    public static function hasRuntimeLicense(string $module): bool
    {
        $tenant = tenant();

        if ($tenant instanceof Tenant && config('tenancy.current') === $tenant && LicenseConfig::isIssuerInstallation()) {
            return self::isEnabledForContext($module);
        }

        return isLicenseValid() && isLicenseValid($module);
    }

    public static function isAvailable(string $module): bool
    {
        if (! self::isEnabledForContext($module)) {
            return false;
        }

        $key = self::class . '.availability';

        if (! app()->bound($key)) {
            return true;
        }

        $resolver = resolve($key);

        return $resolver instanceof Closure && $resolver($module) === true;
    }

    public static function isDisabled(string $module): bool
    {
        return ! self::isEnabled($module);
    }

    public static function enable(string $module): void
    {
        throw_if(tenant() instanceof Tenant, RuntimeException::class, __('core::module.central_only'));

        Cache::lock('modules.change', 900)->block(5, static function () use ($module): void {
            self::clearCache();

            if (self::isEnabled($module)) {
                return;
            }

            self::assertReady($module);
            $appId = config('app.id');

            if (isAppInstalled() && (! is_string($appId) || ! Str::isUuid($appId) || ! self::isValid($module))) {
                throw new RuntimeException(__('core::module.commands.enable.invalid_license', ['module' => $module]));
            }

            if ((isAppInstalled() && ! isLicenseValid()) || ! isLicenseValid($module)) {
                throw new RuntimeException(__('core::module.commands.enable.invalid_license', ['module' => $module]));
            }

            self::migrate($module);
            $path = self::path($module, true, true);

            if (File::put($path, '') === false) {
                throw new RuntimeException(__('core::module.commands.migrate.failed', ['module' => $module]));
            }

            try {
                self::clearCache();
                DB::transaction(static fn () => event(new ModuleEnabled($module)));
            } catch (Throwable $throwable) {
                File::delete($path);
                self::clearCache();

                throw $throwable;
            }
        });
    }

    public static function migrate(string $module): void
    {
        $path = self::pathFor($module, 'migrations');

        if (is_dir($path) && Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]) !== 0) {
            throw new RuntimeException(__('core::module.commands.migrate.failed', ['module' => $module]));
        }
    }

    public static function assertReady(string $module, ?string $path = null): void
    {
        $seen = [];

        foreach (self::get()->where('enabled', true)->where('name', '!=', $module) as $enabledModule) {
            $enabledId = self::normalizeId($enabledModule->id);

            if ($enabledId !== null) {
                $seen[$enabledId] = $enabledModule->name;
            }
        }

        self::assertIdAvailable($module, self::config($module, $path)['id'] ?? null, $seen);

        if (self::availability(self::config($module, $path)) === null
            || ! self::isRequirementsFullFill($module, $path)) {
            throw new Exception(__('core::module.requirements_not_fulfilled', ['module' => $module]));
        }
    }

    public static function disable(string $module): void
    {
        throw_if(tenant() instanceof Tenant, RuntimeException::class, __('core::module.central_only'));

        Cache::lock('modules.change', 900)->block(5, static function () use ($module): void {
            self::clearCache();
            $removed = [];

            try {
                DB::transaction(static function () use ($module, &$removed): void {
                    self::disableDependents($module, $removed);
                });
            } catch (Throwable $throwable) {
                foreach (array_keys($removed) as $name) {
                    touch(self::path($name, true, true));
                }

                throw $throwable;
            } finally {
                self::clearCache();
            }
        });
    }

    /**
     * @return array <string>
     */
    public static function seeders(): array
    {
        $seeders = [];

        $modules = self::get()->where('enabled', true);

        foreach ($modules as $module) {
            if (! self::supportsContext($module->name, tenant() instanceof Tenant)) {
                continue;
            }

            $seederFile = self::pathFor($module->name, 'seeders') . DIRECTORY_SEPARATOR . 'DatabaseSeeder.php';

            if (file_exists($seederFile)) {
                $seeders[] = self::namespace($module->name) . '\\Database\\Seeders\\DatabaseSeeder';
            }
        }

        return $seeders;
    }

    public static function prefix(string $module): string
    {
        return str($module)->kebab()->__toString();
    }

    public static function namespace(string $module): string
    {
        return 'Modules\\' . $module;
    }

    public static function pathFor(string $module, string $for): string
    {
        $path = self::path($module, true);

        $forPath = self::forPath($for);

        if ($forPath === '') {
            return $path;
        }

        return $path . DIRECTORY_SEPARATOR . $forPath;
    }

    public static function forPath(string $for): string
    {
        return match ($for) {
            'app' => 'App',
            'livewire' => self::forPath('app') . DIRECTORY_SEPARATOR . 'Livewire',
            'components' => self::forPath('app') . DIRECTORY_SEPARATOR . 'View' . DIRECTORY_SEPARATOR . 'Components',
            'components-view' => self::forPath('views') . DIRECTORY_SEPARATOR . 'components',
            'config' => 'Config',
            'database' => 'Database',
            'migrations' => self::forPath('database') . DIRECTORY_SEPARATOR . (tenant() instanceof Tenant ? 'Migrations' . DIRECTORY_SEPARATOR . 'tenant' : 'Migrations'),
            'factories' => self::forPath('database') . DIRECTORY_SEPARATOR . 'Factories',
            'seeders' => self::forPath('database') . DIRECTORY_SEPARATOR . 'Seeders',
            'lang' => 'Lang',
            'resources' => 'Resources',
            'routes' => 'Routes',
            'views' => self::forPath('resources') . DIRECTORY_SEPARATOR . 'views',
            default => '',
        };
    }

    /**
     * @return Collection<int, stdClass&object{id: ?string, name: string, prefix: string, enabled: bool, path: string, namespace: string, config: object{requiredModules?: array<int, string>}, is_valid: bool}>
     */
    public static function get(): Collection
    {
        if (! self::$modulesCache instanceof Collection) {
            /** @var Collection<int, stdClass&object{id: ?string, name: string, prefix: string, enabled: bool, path: string, namespace: string, config: object{requiredModules?: array<int, string>}, is_valid: bool}> $modules */
            $modules = collect(self::all())->map(fn (string $module): object => self::info($module));
            self::$modulesCache = $modules;
        }

        return self::$modulesCache;
    }

    public static function info(string $module): stdClass
    {
        $config = (object) self::config($module);

        return (object) [
            'id' => $config->id ?? null,
            'name' => $module,
            'prefix' => self::prefix($module),
            'enabled' => self::isEnabled($module),
            'path' => self::path($module, true),
            'namespace' => self::namespace($module),
            'config' => $config,
            'is_valid' => self::isValid($module),
        ];
    }

    /** @param array<string, mixed>|null $manifest */
    public static function isRegisterForApp(string $module, ?string $path = null, ?array $manifest = null): ?object
    {
        $config = $manifest ?? self::config($module, $path);
        $moduleId = self::normalizeId($config['id'] ?? null);

        $appId = self::normalizeId(config('app.id'));

        if ($appId === null || ! Str::isUuid($appId) || $moduleId === null || ! Str::isUuid($moduleId) || $moduleId === $appId) {
            return null;
        }

        $registeredServerUrl = LicenseConfig::serverUrl() . '/api/module/is-registered-for-app';

        try {
            $response = Http::acceptJson()->withoutRedirecting()->timeout(10)->post($registeredServerUrl, [
                'id' => $moduleId,
                'version' => $config['version'] ?? '0.0',
                'app_id' => $appId,
                'app_version' => config('app.version'),
                'domain' => request()->getHost(),
                'ip' => request()->ip(),
            ]);

            if (! $response->successful()) {
                return null;
            }

            return $response->object();
        } catch (Exception) {
            return null;
        }
    }

    public static function isRequirementsFullFill(string $module, ?string $path = null): bool
    {
        /** @var array<int, string> $requiredModules */
        $requiredModules = self::config($module, $path)['requiredModules'] ?? [];

        if (empty($requiredModules)) {
            return true;
        }

        $modules = self::get()->where('enabled', true);

        /** @var array<int, string> $moduleIds */
        $moduleIds = $modules->pluck('id')->filter()->toArray();

        return array_diff(array_map(self::normalizeId(...), $requiredModules), array_map(self::normalizeId(...), $moduleIds)) === [];
    }

    private static function isEnabledForContext(string $module): bool
    {
        return preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $module) === 1
            && self::isEnabled($module) && self::isValid($module)
            && self::supportsContext($module, tenant() instanceof Tenant);
    }

    /** @param array<string, mixed> $config */
    private static function availability(array $config): ?string
    {
        if (! array_key_exists('availability', $config)) {
            return 'both';
        }

        return in_array($config['availability'], self::AVAILABILITIES, true) ? $config['availability'] : null;
    }

    /** @param array<string, true> $removed */
    private static function disableDependents(string $module, array &$removed): void
    {
        $path = self::path($module, true, true);

        if (isset($removed[$module]) || ! is_file($path)) {
            return;
        }

        if (LicenseConfig::isIssuerFor($module)) {
            throw new RuntimeException(__('core::module.commands.disable.issuer'));
        }

        if (! File::delete($path)) {
            throw new RuntimeException(__('core::module.commands.disable.failed', ['module' => $module, 'error' => $path]));
        }

        $removed[$module] = true;
        self::clearCache();
        $id = self::normalizeId(self::config($module)['id'] ?? null);

        foreach (self::get()->where('enabled', true) as $dependent) {
            if ($id !== null && in_array($id, array_map(self::normalizeId(...), $dependent->config->requiredModules ?? []), true)) {
                self::disableDependents($dependent->name, $removed);
            }
        }

        event(new ModuleDisabled($module));
    }

    /**
     * @param  array<string, string>  $seen
     */
    private static function assertIdAvailable(string $module, mixed $rawId, array $seen): ?string
    {
        $id = self::normalizeId($rawId);

        if ($id === null) {
            return null;
        }

        if ($id === self::normalizeId(config('app.id'))) {
            throw new RuntimeException(__('core::module.matches_app_id', ['module' => $module, 'id' => $id]));
        }

        if (isset($seen[$id])) {
            throw new RuntimeException(__('core::module.duplicate_id', ['module' => $module, 'other' => $seen[$id], 'id' => $id]));
        }

        return $id;
    }

    private static function normalizeId(mixed $id): ?string
    {
        if (! is_string($id)) {
            return null;
        }

        $trimmed = mb_strtolower(mb_trim($id));

        return $trimmed !== '' ? $trimmed : null;
    }
}
