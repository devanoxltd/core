<?php

declare(strict_types=1);

namespace Devanox\Core\Support;

use Devanox\Core\Contracts\Models\Domain as DomainContract;
use Devanox\Core\Contracts\Models\Tenant as TenantContract;
use Devanox\Core\Enums\Domain\Status as DomainStatus;
use Devanox\Core\Enums\Domain\Type;
use Devanox\Core\Enums\Tenant\Status;
use Devanox\Core\Exceptions\TenantContextException;
use Devanox\Core\Helpers\Configuration;
use Devanox\Core\Models\Domain;
use Devanox\Core\Models\Tenant;
use Exception;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Session\Session as SessionContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use RuntimeException;

final class Tenancy
{
    public const string CONTEXT_CHANGED = 'core.tenancy.context-changed';

    public ?TenantContract $tenant;

    /** @var array<string, mixed>|null */
    private ?array $centralConfig = null;

    public function __construct()
    {
        $this->tenant = config('tenancy.enabled', false) === true
            ? $this->getTenantByDomain($this->requestDomain())
            : null;
    }

    public function centralUrl(): ?string
    {
        $url = data_get($this->centralConfig, 'app.url', config('app.url'));

        return is_string($url) ? $url : null;
    }

    /**
     * Get a setting value by key.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->tenant instanceof TenantContract ? ($this->tenant->{$key} ?? $default) : $default;
    }

    public function requestDomain(): string
    {
        try {
            return request()->getHost();
        } catch (Exception) {
            $appDomain = config('app.domain', 'localhost');

            return is_string($appDomain) ? $appDomain : 'localhost';
        }
    }

    /**
     * @return array<int, string>
     */
    public function centralDomains(): array
    {
        /** @var array<int, string> $domains */
        $domains = config('tenancy.central_domains', []);

        return $domains;
    }

    public function appDomain(?string $hostname = null): string
    {
        if (! $hostname) {
            $hostname = $this->requestDomain();
        }

        $centralDomains = $this->centralDomains();

        $matched = collect($centralDomains)
            ->sortByDesc(fn (string $domain): int => mb_strlen($domain))
            ->first(fn (string $domain): bool => $hostname === $domain || str_ends_with($hostname, '.' . $domain));

        $appDomain = config('app.domain', 'localhost');

        return $matched ?: (is_string($appDomain) ? $appDomain : 'localhost');
    }

    public function isAppSubdomain(?string $hostname = null): bool
    {
        if (! $hostname) {
            $hostname = $this->requestDomain();
        }

        if ($this->isAppDomain($hostname)) {
            return false;
        }

        return array_any($this->centralDomains(), fn (string $domain): bool => $domain !== '' && str_ends_with($hostname, '.' . $domain));
    }

    public function isAppDomain(?string $hostname = null): bool
    {
        if (! $hostname) {
            $hostname = $this->requestDomain();
        }

        return in_array($hostname, $this->centralDomains(), true);
    }

    public function tenantDomain(string $hostname): string
    {
        return $this->isAppSubdomain($hostname) ? Str::beforeLast($hostname, '.' . $this->appDomain($hostname)) : $hostname;
    }

    public function isUnregisteredDomain(string $hostname): bool
    {
        /** @var class-string<Model&DomainContract> $domainClass */
        $domainClass = config('tenancy.models.domain', Domain::class);

        return $domainClass::query()
            ->where('domain', $this->tenantDomain($hostname))
            ->where('type', $this->isAppSubdomain($hostname) ? Type::Subdomain : Type::Domain)
            ->doesntExist();
    }

    public function getTenantByDomain(string $domain): ?TenantContract
    {
        if (config('tenancy.enabled', false) !== true) {
            return null;
        }

        if ($this->isAppDomain($domain)) {
            return null;
        }

        $type = $this->isAppSubdomain($domain) ? Type::Subdomain : Type::Domain;
        $domain = $this->tenantDomain($domain);

        /** @var class-string<Model&TenantContract> $tenantClass */
        $tenantClass = config('tenancy.models.tenant', Tenant::class);

        /** @var Builder<Model&TenantContract> $query */
        $query = $tenantClass::query();

        try {
            $matches = $query
                ->whereHas('domains', function (Builder $query) use ($domain, $type): void {
                    $query->where('domain', $domain)->where('type', $type)
                        ->where('status', DomainStatus::Active);
                })
                ->with([
                    'domains' => function (HasMany $query) use ($domain, $type): void {
                        $query->where('domain', $domain)->where('type', $type)
                            ->where('status', DomainStatus::Active);
                    },
                ])
                ->where('status', Status::Active)
                ->limit(2)->get();

            /** @var (Model&TenantContract)|null $tenant */
            $tenant = $matches->count() === 1 ? $matches->first() : null;
        } catch (QueryException) {
            $tenant = null;
        } catch (Exception $e) {
            Log::error($e->getMessage(), ['domain' => $domain]);
            $tenant = null;
        }

        return $tenant;
    }

    public function setTenant(TenantContract $tenant): string
    {
        if (config('tenancy.enabled', false) !== true) {
            throw new TenantContextException(__('core::tenancy.exceptions.context_unavailable'));
        }

        $originalTenant = $this->tenant;
        $originalConfig = config()->all();
        $centralConfig = $this->centralConfig;
        $initialized = false;

        try {
            $this->tenant = $tenant;
            $connectionName = $this->setTenantConfig();

            if ($connectionName === null) {
                throw new TenantContextException(__('core::tenancy.exceptions.context_initialization_failed'));
            }

            $context = resolve(TenantDatabaseContext::class);
            $context->connection($context->activeTenantId($this), $this);

            event(self::CONTEXT_CHANGED);
            $initialized = true;

            return $connectionName;
        } catch (RuntimeException $runtimeException) {
            throw_if($runtimeException instanceof TenantContextException, $runtimeException);

            throw new TenantContextException($runtimeException->getMessage(), $runtimeException->getCode(), previous: $runtimeException);
        } finally {
            if (! $initialized) {
                $this->tenant = $originalTenant;
                $this->centralConfig = $centralConfig;
                $this->restoreConfig($originalConfig);
            }
        }
    }

    public function setTenantConfig(): ?string
    {
        if (config('tenancy.enabled', false) !== true) {
            throw new TenantContextException(__('core::tenancy.exceptions.context_unavailable'));
        }

        $tenant = $this->tenant;

        if (! $tenant instanceof TenantContract) {
            return null;
        }

        if ($this->centralConfig !== null) {
            $this->restoreConfig($this->centralConfig);
        }

        /** @var Collection<int, DomainContract&Model> $domains */
        $domains = $tenant->domains;

        $config = [
            'app' => [],
            'session' => [],
            'permission' => ['cache' => []],
            'database' => ['connections' => []],
            'cache' => ['stores' => []],
            'queue' => ['connections' => []],
            'tenancy' => [
                'current' => $tenant,
                'database' => [],
            ],
        ];

        $domain = $domains->where('status', DomainStatus::Active)->first();

        if ($domain !== null) {
            $config['app']['url'] = $domain->url;
        } else {
            $config['app']['url'] = $this->requestDomain();
        }

        /** @var array<array-key, mixed> $tenantConfigs */
        $tenantConfigs = collect($tenant->config)->toArray();

        /** @var array<string, mixed> $tenantDbConfigs */
        $tenantDbConfigs = $tenantConfigs['database'] ?? [];

        if (empty($tenantDbConfigs)) {
            return null;
        }

        if (isset($tenantDbConfigs['password']) && is_string($tenantDbConfigs['password'])) {
            $tenantDbConfigs['password'] = Secret::decrypt($tenantDbConfigs['password'])
                ?? throw new TenantContextException(__('core::tenancy.exceptions.context_initialization_failed'));
        }

        // unset database from tenantConfigs to avoid overwriting the database connection settings
        unset($tenantConfigs['database']);

        $tenantId = resolve(TenantDatabaseContext::class)->activeTenantId($this);

        $config['session']['cookie'] = config()->string('session.cookie', 'laravel_session') . '_tenant_' . $tenantId;
        $config['session']['domain'] = null;

        if (config('session.driver') === 'database') {
            $config['session']['connection'] = 'mysql_tenant_' . $tenantId;
        }

        $config['permission']['cache']['key'] = 'tenant.' . $tenantId . '.permission.cache';
        $tenantConnectionName = 'mysql_tenant_' . $tenantId;
        $tenantDefaultConnectionName = 'database_tenant_' . $tenantId;

        /** @var array<string, mixed> $mysqlConnection */
        $mysqlConnection = config('database.connections.mysql', []);

        /** @var array<string, mixed> $cacheDatabase */
        $cacheDatabase = config('cache.stores.database', []);

        /** @var array<string, mixed> $queueDatabase */
        $queueDatabase = config('queue.connections.database', []);

        unset($mysqlConnection['url'], $mysqlConnection['read'], $mysqlConnection['write']);

        if (isset($tenantDbConfigs['host'])) {
            unset($mysqlConnection['unix_socket']);
        }

        if (isset($tenantDbConfigs['url']) || isset($tenantDbConfigs['read']) || isset($tenantDbConfigs['write'])) {
            throw new TenantContextException(__('core::tenancy.exceptions.context_initialization_failed'));
        }

        $config['database']['connections'][$tenantConnectionName] = array_merge($mysqlConnection, $tenantDbConfigs);

        $config['cache']['stores'][$tenantDefaultConnectionName] = $cacheDatabase;
        $config['cache']['stores'][$tenantDefaultConnectionName]['connection'] = $tenantConnectionName;
        $config['cache']['stores'][$tenantDefaultConnectionName]['lock_connection'] = $tenantConnectionName;

        if (data_get($tenantConfigs, 'cache.default') === 'array') {
            $config['cache']['stores'][$tenantDefaultConnectionName] = ['driver' => 'array'];
        }

        $config['queue']['connections'][$tenantDefaultConnectionName] = $queueDatabase;
        $config['queue']['connections'][$tenantDefaultConnectionName]['connection'] = $tenantConnectionName;

        $config['database']['default'] = $tenantConnectionName;
        $config['tenancy']['database']['tenant_connection'] = $tenantConnectionName;
        $config['cache']['default'] = $tenantDefaultConnectionName;
        $config['queue']['default'] = $tenantDefaultConnectionName;

        // merge tenant configs into the main config array if any tenant configs are present
        if ($tenantConfigs !== []) {
            foreach ($tenantConfigs as $key => $value) {
                if (is_string($key) && ! str_contains($key, '.') && config($key) === null && ! isset($config[$key])) {
                    $config[$key] = $value;
                }
            }
        }

        $this->centralConfig ??= config()->all();
        Configuration::apply($config);

        return $tenantConnectionName;
    }

    public function initializeTenant(): void
    {
        if (! $this->tenant instanceof TenantContract) {
            return;
        }

        $originalTenant = $this->tenant;
        $originalConfig = config()->all();
        $centralConfig = $this->centralConfig;
        $initialized = false;

        try {
            $tenantConnectionName = $this->setTenantConfig();

            if (! $tenantConnectionName) {
                throw new Exception(__('core::tenancy.exceptions.database_configurations_not_found', ['name' => (string) $this->tenant->name]));
            }

            if (! DB::connection($tenantConnectionName)->getDatabaseName()) {
                throw new Exception(__('core::tenancy.exceptions.database_configurations_not_found', ['name' => (string) $this->tenant->name]));
            }

            $context = resolve(TenantDatabaseContext::class);
            $context->connection($context->activeTenantId($this), $this);

            event(self::CONTEXT_CHANGED);
            $initialized = true;
        } finally {
            if (! $initialized) {
                $this->tenant = $originalTenant;
                $this->centralConfig = $centralConfig;
                $this->restoreConfig($originalConfig);
            }
        }
    }

    public function unsetTenant(): void
    {
        $this->tenant = null;

        if ($this->centralConfig !== null) {
            $this->restoreConfig($this->centralConfig);
            $this->centralConfig = null;
        } else {
            config(['tenancy.current' => null]);

            if (config('tenancy.enabled', false) === true) {
                config(['database.default' => config('tenancy.database.central_connection', config('database.default'))]);
            }
        }
    }

    /**
     * Run a callback under a specific tenant context.
     *
     * @template T
     * @template TContext of TenantContract|null
     *
     * @param  TContext  $tenant
     * @param  callable(TContext): T  $callback
     * @return T
     */
    public function run(?TenantContract $tenant, callable $callback): mixed
    {
        $originalTenant = $this->tenant;

        /** @var array<string, mixed> $originalConfig */
        $originalConfig = config()->all();
        $centralConfig = $this->centralConfig;

        try {
            if (! $tenant instanceof TenantContract) {
                $this->unsetTenant();
            } else {
                $this->setTenant($tenant);
            }

            if ($originalTenant?->getKey() === $tenant?->getKey()) {
                return $callback($tenant);
            }

            $auth = resolve(AuthManager::class);
            $sessions = resolve(SessionManager::class);
            $store = resolve(SessionContract::class);
            $request = request();
            $previousSession = $request->hasSession() ? $request->session() : null;

            try {
                $isolated = clone $auth;
                $isolated->forgetGuards();
                $isolated->resolveUsersUsing(static fn (?string $guard = null) => $isolated->guard($guard)->user());
                Auth::swap($isolated);
                app()->forgetInstance('auth.driver');
                Session::swap(new SessionManager(app()));
                app()->forgetInstance('session.store');

                if ($previousSession !== null) {
                    $request->setLaravelSession(resolve(SessionContract::class));
                }

                return $callback($tenant);
            } finally {
                Auth::swap($auth);
                app()->forgetInstance('auth.driver');
                Session::swap($sessions);
                app()->instance('session.store', $store);

                if ($previousSession !== null) {
                    $request->setLaravelSession($previousSession);
                }
            }
        } finally {
            $this->tenant = $originalTenant;
            $this->centralConfig = $centralConfig;
            $this->restoreConfig($originalConfig);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreConfig(array $snapshot): void
    {
        foreach (array_keys(array_diff_key(config()->all(), $snapshot)) as $key) {
            config()->offsetUnset($key);
        }

        config($snapshot);
        event(self::CONTEXT_CHANGED);
    }
}
