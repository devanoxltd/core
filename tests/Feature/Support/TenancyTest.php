<?php

declare(strict_types=1);

use Devanox\Core\Events\Tenant\Created;
use Devanox\Core\Exceptions\TenantContextException;
use Devanox\Core\Models\Domain;
use Devanox\Core\Models\Tenant;
use Devanox\Core\Support\Secret;
use Devanox\Core\Support\Tenancy;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Event::fake([Created::class]);
    Tenant::query()->forceDelete();

    $this->tenant = Tenant::query()->forceCreate([
        'id' => 1,
        'user_id' => 1,
        'name' => 'Tenant 1',
        'email' => 'test@example.com',
        'status' => 'active',
        'config' => [
            'database' => [
                'database' => ':memory:',
                'driver' => 'sqlite',
            ],
            'custom_key' => 'custom_value',
        ],
    ]);

    $this->domain = $this->tenant->domains()->create([
        'domain' => 't1',
        'status' => 'active',
    ]);
});

afterEach(function (): void {
    (new Tenancy)->unsetTenant();
    Mockery::close();
});

it('instantiates empty tenancy when request domain is app domain', function (): void {
    Config::set('app.domain', 'localhost');
    Config::set('tenancy.central_domains', ['localhost']);

    $request = request();
    $request->headers->set('HOST', 'localhost');

    $tenancy = new Tenancy;

    expect($tenancy->tenant)->toBeNull();
});

it('does not resolve tenant domains when tenancy is disabled', function (): void {
    Config::set('tenancy.enabled', false);
    Config::set('tenancy.central_domains', ['myapp.com']);
    request()->headers->set('HOST', 't1.myapp.com');

    $tenancy = new Tenancy;

    expect($tenancy->tenant)->toBeNull()
        ->and($tenancy->getTenantByDomain('t1.myapp.com'))->toBeNull();
});

it('returns setting value from tenant', function (): void {
    $tenancy = new Tenancy;
    $tenancy->tenant = $this->tenant;

    expect($tenancy->get('name'))->toBe('Tenant 1')
        ->and($tenancy->get('missing_key', 'default'))->toBe('default');

    $tenancy->tenant = null;
    expect($tenancy->get('name', 'fallback'))->toBe('fallback');
});

it('resolves request domain from request or config', function (): void {
    $tenancy = new Tenancy;

    $request = request();
    $request->headers->set('HOST', 'example.com');

    expect($tenancy->requestDomain())->toBe('example.com');

    // Simulate exception
    $mockRequest = Mockery::mock(Request::class)->makePartial();
    $mockRequest->shouldReceive('getHost')->andThrow(new Exception('No host'));
    app()->instance('request', $mockRequest);

    Config::set('app.domain', 'fallback.com');
    expect($tenancy->requestDomain())->toBe('fallback.com');
});

it('identifies central domains', function (): void {
    Config::set('tenancy.central_domains', ['domain1.com', 'domain2.com']);
    $tenancy = new Tenancy;

    expect($tenancy->centralDomains())->toBe(['domain1.com', 'domain2.com']);
});

it('determines app domain correctly', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com']);
    Config::set('app.domain', 'myapp.com');

    $tenancy = new Tenancy;

    expect($tenancy->appDomain('tenant.myapp.com'))->toBe('myapp.com')
        ->and($tenancy->appDomain('other.com'))->toBe('myapp.com');
});

it('checks if hostname is app subdomain', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com']);
    Config::set('app.domain', 'myapp.com');

    $tenancy = new Tenancy;

    expect($tenancy->isAppSubdomain('tenant.myapp.com'))->toBeTrue()
        ->and($tenancy->isAppSubdomain('myapp.com'))->toBeFalse()
        ->and($tenancy->isAppSubdomain('other.com'))->toBeFalse();
});

it('checks if hostname is app domain', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com', 'localhost']);
    $tenancy = new Tenancy;

    expect($tenancy->isAppDomain('myapp.com'))->toBeTrue()
        ->and($tenancy->isAppDomain('tenant.myapp.com'))->toBeFalse();
});

it('gets tenant domain from hostname', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com']);
    Config::set('app.domain', 'myapp.com');
    $tenancy = new Tenancy;

    expect($tenancy->tenantDomain('tenant.myapp.com'))->toBe('tenant')
        ->and($tenancy->tenantDomain('customdomain.com'))->toBe('customdomain.com');
});

it('gets tenant by domain', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com']);
    Config::set('app.domain', 'myapp.com');
    $tenancy = new Tenancy;

    $tenant = $tenancy->getTenantByDomain('t1.myapp.com');
    expect($tenant)->not->toBeNull()
        ->and($tenant->id)->toBe(1);

    $tenant2 = $tenancy->getTenantByDomain('missing.myapp.com');
    expect($tenant2)->toBeNull();
});

it('returns null when getting tenant by central domain', function (): void {
    Config::set('tenancy.central_domains', ['myapp.com']);
    $tenancy = new Tenancy;
    expect($tenancy->getTenantByDomain('myapp.com'))->toBeNull();
});

it('sets tenant and configuration', function (): void {
    $tenancy = new Tenancy;
    $connectionName = $tenancy->setTenant($this->tenant);

    expect($connectionName)->toBe('mysql_tenant_1')
        ->and(config('database.connections.mysql_tenant_1.database'))->toBe(':memory:')
        ->and(config('database.default'))->toBe('mysql_tenant_1')
        ->and(config('cache.default'))->toBe('database_tenant_1')
        ->and(config('custom_key'))->toBe('custom_value');

    $tenancy->unsetTenant();
});

it('rejects a tenant with no database config and restores the previous context', function (): void {
    $tenantWithoutDb = Tenant::query()->forceCreate(['id' => 2, 'user_id' => 1, 'name' => 'T2', 'email' => 'test@example.com', 'status' => 'active']);
    $tenancy = new Tenancy;
    $central = config('database.default');

    expect(fn (): string => $tenancy->setTenant($tenantWithoutDb))->toThrow(RuntimeException::class)
        ->and($tenancy->tenant)->toBeNull()
        ->and(config('database.default'))->toBe($central);
});

it('sets config with fallback domain url', function (): void {
    $this->domain->delete();

    $tenancy = new Tenancy;
    request()->headers->set('HOST', 'fallback.com');
    $tenancy->setTenantConfig();

    // Because tenant has no active domains, it uses request domain
    expect(config('app.url'))->toBe('http://localhost');
});

it('initializes tenant successfully', function (): void {
    $tenancy = new Tenancy;
    $tenancy->tenant = $this->tenant;
    $tenancy->initializeTenant();

    expect(config('database.default'))->toBe('mysql_tenant_1');

    $tenancy->unsetTenant();
});

it('throws exception during initialize if no database config', function (): void {
    $tenantWithoutDb = Tenant::query()->forceCreate(['id' => 2, 'user_id' => 1, 'name' => 'T2', 'email' => 'test@example.com', 'status' => 'active']);
    $tenancy = new Tenancy;
    $tenancy->tenant = $tenantWithoutDb;

    expect(fn () => $tenancy->initializeTenant())->toThrow(Exception::class, 'Tenant `T2` database configurations not found');
});

it('throws exception if database connection fails validation', function (): void {
    $tenantInvalidDb = Tenant::query()->forceCreate([
        'id' => 3,
        'user_id' => 1,
        'name' => 'T3',
        'email' => 'test@example.com',
        'status' => 'active',
        'config' => [
            'database' => [
                'database' => '', // Empty db name should fail getDatabaseName check
                'driver' => 'sqlite',
            ],
        ],
    ]);

    $tenancy = new Tenancy;
    $tenancy->tenant = $tenantInvalidDb;

    expect(fn () => $tenancy->initializeTenant())->toThrow(Exception::class, 'Tenant `T3` database configurations not found');
});

it('unsets tenant and resets configuration', function (): void {
    Config::set('tenancy.database.central_connection', 'sqlite');

    $tenancy = new Tenancy;
    $tenancy->setTenant($this->tenant);

    expect($tenancy->tenant)->not->toBeNull();

    $tenancy->unsetTenant();

    expect($tenancy->tenant)->toBeNull()
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('cache.default'))->toBe('array')
        ->and(config('tenancy.current'))->toBeNull();
});

it('catches QueryException when getting tenant', function (): void {
    Config::set('tenancy.models.domain', FakeDomainModelForTenancyTest::class);

    $tenancy = new Tenancy;
    $tenant = $tenancy->getTenantByDomain('fail.com');
    expect($tenant)->toBeNull();
});

final class FakeDomainModelForTenancyTest extends Domain
{
    public function newQuery(): void
    {
        throw new QueryException('sqlite', 'SELECT *', [], new Exception('db error'));
    }
}

it('catches generic Exception when getting tenant', function (): void {
    Config::set('tenancy.models.domain', FakeDomainModelExceptionForTenancyTest::class);

    $tenancy = new Tenancy;

    Log::shouldReceive('error')->once();
    $tenant = $tenancy->getTenantByDomain('fail.com');
    expect($tenant)->toBeNull();
});

final class FakeDomainModelExceptionForTenancyTest extends Domain
{
    public function newQuery(): void
    {
        throw new Exception('general error');
    }
}

it('catches exception in requestDomain and falls back to config', function (): void {
    $request = Mockery::mock(Request::class)->makePartial();
    $request->shouldReceive('getHost')->andThrow(new Exception('invalid host'));
    $this->app->instance('request', $request);

    config(['app.domain' => 'fallback-domain.com']);

    $tenancy = new Tenancy;
    expect($tenancy->requestDomain())->toBe('fallback-domain.com');
});

it('tests domain helper methods', function (): void {
    config(['tenancy.central_domains' => ['example.com', 'app.localhost']]);
    config(['app.domain' => 'example.com']);

    $tenancy = new Tenancy;

    // appDomain
    expect($tenancy->appDomain('test.example.com'))->toBe('example.com')
        ->and($tenancy->appDomain('unknown.com'))->toBe('example.com');

    // isAppSubdomain
    expect($tenancy->isAppSubdomain('test.example.com'))->toBeTrue()
        ->and($tenancy->isAppSubdomain('example.com'))->toBeFalse()
        ->and($tenancy->isAppSubdomain('unknown.com'))->toBeFalse();

    // isAppDomain
    expect($tenancy->isAppDomain('example.com'))->toBeTrue()
        ->and($tenancy->isAppDomain('unknown.com'))->toBeFalse();

    // tenantDomain
    expect($tenancy->tenantDomain('test.example.com'))->toBe('test')
        ->and($tenancy->tenantDomain('custom-domain.com'))->toBe('custom-domain.com');

    // test with null/default hostname
    $request = Mockery::mock(Request::class)->makePartial();
    $request->shouldReceive('getHost')->andReturn('test.example.com');
    app()->instance('request', $request);

    expect($tenancy->isAppSubdomain())->toBeTrue()
        ->and($tenancy->isAppDomain())->toBeFalse()
        ->and($tenancy->appDomain())->toBe('example.com');
});

it('tests tenancy helper file can be required multiple times', function (): void {
    // This will hit the false branch of function_exists in the helper file
    require __DIR__ . '/../../../app/Helpers/tenancy.php';

    expect(function_exists('Devanox\Core\Helpers\tenancy'))->toBeTrue()
        ->and(function_exists('Devanox\Core\Helpers\tenant'))->toBeTrue();
});

it('decrypts the tenant database password when building the connection', function (): void {
    $this->tenant->config = collect([
        'database' => [
            'database' => ':memory:',
            'driver' => 'sqlite',
            'password' => Secret::encrypt('s3cret'),
        ],
    ]);
    $this->tenant->save();

    (new Tenancy)->setTenant($this->tenant->fresh());

    expect(config('database.connections.mysql_tenant_1.password'))->toBe('s3cret');
});

it('uses the longest complete central suffix and never resolves a lookalike as a subdomain', function (): void {
    config(['tenancy.central_domains' => ['example.test', 'app.example.test']]);
    $tenancy = new Tenancy;

    expect($tenancy->tenantDomain('t1.app.example.test'))->toBe('t1')
        ->and($tenancy->tenantDomain('badexample.test'))->toBe('badexample.test')
        ->and($tenancy->isAppSubdomain('badexample.test'))->toBeFalse()
        ->and($tenancy->isAppSubdomain('app.example.test'))->toBeFalse();
});

it('restores central settings across nested tenant switches and exceptions', function (): void {
    $tenancy = resolve(Tenancy::class);
    config(['queue.default' => 'sync', 'session.cookie' => 'central_session', 'app.url' => 'https://central.test']);
    $other = $this->tenant->replicate();
    $other->id = 2;
    $other->config = collect(['database' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $other->setRelation('domains', $this->tenant->domains);

    request()->setLaravelSession(resolve(Session::class));
    session(['scope' => 'central']);

    $tenancy->run($this->tenant, function () use ($tenancy, $other): void {
        expect(request()->session()->has('scope'))->toBeFalse();
        session(['scope' => 'first']);

        $cookie = config('session.cookie');
        expect($cookie)->not->toBe('central_session');

        try {
            $tenancy->run($other, function () use ($cookie): void {
                expect(request()->session()->has('scope'))->toBeFalse()
                    ->and(config('custom_key'))->toBeNull()
                    ->and(config('session.cookie'))->not->toBe($cookie)
                    ->and(config('database.default'))->toBe('mysql_tenant_2');

                throw new LogicException('failed job');
            });
        } catch (LogicException $logicException) {
            expect($logicException->getMessage())->toBe('failed job');
        }

        expect(request()->session()->get('scope'))->toBe('first')
            ->and(config('custom_key'))->toBe('custom_value')
            ->and(config('session.cookie'))->toBe($cookie)
            ->and(config('database.default'))->toBe('mysql_tenant_1');
    });
    expect(request()->session()->get('scope'))->toBe('central')
        ->and(config('custom_key'))->toBeNull()
        ->and(config('queue.default'))->toBe('sync')
        ->and(config('app.url'))->toBe('https://central.test')
        ->and(config('session.cookie'))->toBe('central_session');
});

it('does not treat a bare tenant label as a custom domain or an inactive tenant as routable', function (): void {
    config(['tenancy.central_domains' => ['example.test']]);
    $tenancy = new Tenancy;
    expect($tenancy->getTenantByDomain('t1'))->toBeNull()
        ->and($tenancy->getTenantByDomain('t1.example.test')?->getKey())->toBe(1);
    $this->tenant->update(['status' => 'suspended']);
    expect($tenancy->getTenantByDomain('t1.example.test'))->toBeNull();
});

it('rolls back a context switch when the tenant password cannot be decrypted', function (): void {
    $this->tenant->config = collect(['database' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'password' => Secret::PREFIX . 'corrupt',
    ]]);
    $tenancy = new Tenancy;
    expect(fn (): string => $tenancy->setTenant($this->tenant))->toThrow(TenantContextException::class)
        ->and($tenancy->tenant)->toBeNull()
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.mysql_tenant_1'))->toBeNull();
});

it('sets tenant session connection, strips central unix socket when host is set, and configures array cache store', function (): void {
    config([
        'session.driver' => 'database',
        'database.connections.mysql.unix_socket' => '/tmp/mysql.sock',
    ]);

    $this->tenant->config = collect([
        'database' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'host' => '127.0.0.1',
        ],
        'cache' => [
            'default' => 'array',
        ],
    ]);
    $this->tenant->save();

    (new Tenancy)->setTenant($this->tenant->fresh());

    expect(config('session.connection'))->toBe('mysql_tenant_1')
        ->and(array_key_exists('unix_socket', config('database.connections.mysql_tenant_1')))->toBeFalse()
        ->and(config('cache.stores.database_tenant_1'))->toBe(['driver' => 'array']);
});

it('rolls back a context switch when tenant database config defines forbidden routing keys', function (array $override): void {
    $this->tenant->config = collect([
        'database' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            ...$override,
        ],
    ]);

    $tenancy = new Tenancy;

    expect(fn (): string => $tenancy->setTenant($this->tenant))->toThrow(TenantContextException::class)
        ->and($tenancy->tenant)->toBeNull()
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.mysql_tenant_1'))->toBeNull();
})->with([
    'url' => [['url' => 'mysql://example.test/db']],
    'read' => [['read' => ['host' => '127.0.0.2']]],
    'write' => [['write' => ['host' => '127.0.0.3']]],
]);
