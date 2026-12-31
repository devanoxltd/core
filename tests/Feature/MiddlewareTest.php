<?php

declare(strict_types=1);

use Devanox\Core\Events\Tenant\Created as TenantCreated;
use Devanox\Core\Http\Middleware\InstallApp;
use Devanox\Core\Http\Middleware\License as LicenseMiddleware;
use Devanox\Core\Models\License;
use Devanox\Core\Models\Tenant;
use Devanox\Core\Providers\CoreServiceProvider;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Devanox\Core\Support\TenantDatabaseContext;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Devanox\Core\Helpers\tenancy;

function withNonTestingEnvironment(callable $callback): void
{
    $originalEnv = resolve('env');
    app()->instance('env', 'production');

    try {
        $callback();
    } finally {
        app()->instance('env', $originalEnv);
    }
}

function installedFilePath(): string
{
    return storage_path('installed');
}

function markAppInstalled(): void
{
    $path = installedFilePath();

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o755, true);
    }

    touch($path);
}

function markAppNotInstalled(): void
{
    $path = installedFilePath();

    if (is_file($path)) {
        File::delete($path);
    }
}

beforeEach(function (): void {
    markAppNotInstalled();
    License::query()->delete();
});

afterEach(function (): void {
    markAppNotInstalled();
    License::query()->delete();
});

it('lets requests through when app is installed', function (): void {
    markAppInstalled();

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/');
        $response = (new InstallApp)->handle($request, fn (): Response => new Response('OK'));

        expect($response->getContent())->toBe('OK');
    });
});

it('serves the installed app with central links on an unregistered host', function (): void {
    markAppInstalled();
    License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now()]));
    config(['tenancy.central_domains' => ['example.com']]);
    Route::get('/home', static fn (): string => route('login'));

    withNonTestingEnvironment(function (): void {
        $this->get('https://missing.example.com/home')
            ->assertOk()
            ->assertContent('https://example.com/login');
    });
});

it('does not expose the installer on an unregistered host', function (): void {
    $this->get('https://unregistered.test/install')->assertNotFound();
});

it('redirects to install route when app is not installed', function (): void {
    withNonTestingEnvironment(function (): void {
        $request = Request::create('/');
        $response = (new InstallApp)->handle($request, fn (): Response => new Response('OK'));

        expect($response->isRedirect())->toBeTrue()
            ->and($response->headers->get('Location'))->toContain('install');
    });
});

it('returns json forbidden when api request and app is not installed', function (): void {
    withNonTestingEnvironment(function (): void {
        $request = Request::create('/api/data', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = (new InstallApp)->handle($request, fn (): Response => new Response('OK'));

        expect($response->getStatusCode())->toBe(403)
            ->and($response->getContent())->toContain(trans('core::install.not_installed'));
    });
});

it('allows install route when app is not installed', function (): void {
    withNonTestingEnvironment(function (): void {
        $request = Request::create('/install');
        $response = (new InstallApp)->handle($request, fn (): Response => new Response('install page'));

        expect($response->getContent())->toBe('install page');
    });
});

it('uses fallback routes when config route_allow is empty', function (): void {
    config(['core.route_allow' => []]);

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/livewire-fake/test');
        $response = (new InstallApp)->handle($request, fn (): Response => new Response('livewire page'));

        expect($response->getContent())->toBe('livewire page');
    });
});

it('redirects to license route when app is installed but not licensed', function (): void {
    markAppInstalled();

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/');
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'));

        expect($response->isRedirect())->toBeTrue()
            ->and($response->headers->get('Location'))->toBe(route('devanox.license.verify'));
    });
});

it('lets requests through when license is valid', function (): void {
    markAppInstalled();
    License::query()->create(signedAttributes([
        'key' => 'valid-license',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
    ]));

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/');
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'));

        expect($response->getContent())->toBe('OK');
    });
});

it('redirects to license route when installed but license invalid', function (): void {
    markAppInstalled();
    License::query()->create(['key' => 'invalid-license', 'status' => 'invalid', 'purchase_at' => now(), 'support_until' => now()->addYear()]);

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/');
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'));

        expect($response->isRedirect())->toBeTrue()
            ->and($response->headers->get('Location'))->toBe(route('devanox.license.verify'));
    });
});

it('returns json forbidden when api request and license invalid', function (): void {
    markAppInstalled();
    License::query()->create(['key' => 'invalid-license', 'status' => 'invalid', 'purchase_at' => now(), 'support_until' => now()->addYear()]);

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/api/data', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'));

        expect($response->getStatusCode())->toBe(403)
            ->and($response->getContent())->toContain(trans('core::install.not_activated'));
    });
});

it('allows license verify route when installed but license invalid', function (): void {
    markAppInstalled();
    License::query()->create(['key' => 'invalid-license', 'status' => 'invalid', 'purchase_at' => now(), 'support_until' => now()->addYear()]);

    withNonTestingEnvironment(function (): void {
        $request = Request::create(route('devanox.license.verify', absolute: false));
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('license page'));

        expect($response->getContent())->toBe('license page');
    });
});

it('redirects license path when installed but license invalid', function (): void {
    markAppInstalled();
    License::query()->create(['key' => 'invalid-license', 'status' => 'invalid', 'purchase_at' => now(), 'support_until' => now()->addYear()]);

    withNonTestingEnvironment(function (): void {
        $request = Request::create('/license');
        $response = (new LicenseMiddleware)->handle($request, fn (): Response => new Response('license management'));

        expect($response->isRedirect())->toBeTrue()
            ->and($response->headers->get('Location'))->toBe(route('devanox.license.verify'));
    });
});

it('detects the genuine license server only when the module signer and matching ed25519 private key exist', function (): void {
    $check = new ReflectionMethod(LicenseConfig::class, 'isGenuineLicenseServer');

    $serverPair = sodium_crypto_sign_keypair();
    $serverPublic = base64_encode(sodium_crypto_sign_publickey($serverPair));

    $attackerPair = sodium_crypto_sign_keypair();

    $stub = new class
    {
        public ?string $signature = null;

        public function signIssuerChallenge(string $challenge): ?string
        {
            return $this->signature;
        }
    };

    $stubClass = $stub::class;
    app()->instance($stubClass, $stub);

    // Missing module class or missing challenge method fails closed
    expect($check->invoke(null, 'Modules\\License\\MissingSigner', $serverPublic))->toBeFalse()
        ->and($check->invoke(null, LicenseMiddleware::class, $serverPublic))->toBeFalse();

    // Missing or malformed public key fails closed
    expect($check->invoke(null, $stubClass, null))->toBeFalse()
        ->and($check->invoke(null, $stubClass, ''))->toBeFalse()
        ->and($check->invoke(null, $stubClass, 'bad-public-key'))->toBeFalse();

    expect($check->invoke(null, $stubClass, $serverPublic))->toBeFalse();

    $stub->signature = 'invalid';
    expect($check->invoke(null, $stubClass, $serverPublic))->toBeFalse();

    $stub->signature = sodium_crypto_sign_detached('old challenge', sodium_crypto_sign_secretkey($attackerPair));
    expect($check->invoke(null, $stubClass, $serverPublic))->toBeFalse();

    $stub->signature = sodium_crypto_sign_detached('old challenge', sodium_crypto_sign_secretkey($serverPair));
    expect($check->invoke(null, $stubClass, $serverPublic))->toBeFalse();

    // Non-object container binding fails closed
    app()->instance($stubClass, 'not-an-object');
    expect($check->invoke(null, $stubClass, $serverPublic))->toBeFalse();
});

it('checks the module independently of the application on each request', function (): void {
    markAppInstalled();
    createFakeModule('Reports', ['id' => TEST_MODULE_ID, 'availability' => 'tenant'], true);
    config(['tenancy.enabled' => false]);
    License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now()]));
    $license = License::query()->create(signedAttributes([
        'key' => 'module', 'is_module' => true, 'module_name' => 'Reports',
        'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now(),
    ]));

    withNonTestingEnvironment(function () use ($license): void {
        $request = Request::create('/reports');
        $handle = fn (): SymfonyResponse => (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'), 'Reports');
        expect($handle()->getStatusCode())->toBe(200);
        $license->update(['status' => 'invalid']);
        expect($handle()->getStatusCode())->toBe(403);
        $license->update(['status' => 'valid', 'expires_at' => now()->subMinute()]);
        expect($handle()->getStatusCode())->toBe(403);
        $license->delete();
        expect($handle()->getStatusCode())->toBe(403);
    });
});

it('allows module requests and work only while the issuer proves its identity', function (): void {
    $pair = sodium_crypto_sign_keypair();
    $signer = new class
    {
        public ?string $key = null;

        public function signIssuerChallenge(string $challenge): ?string
        {
            return $this->key === null ? null : sodium_crypto_sign_detached('core-issuer:' . $challenge, $this->key);
        }
    };
    $signer->key = sodium_crypto_sign_secretkey($pair);

    $class = 'Modules\\License\\App\\Services\\OfflineTokenSigner';
    app()->instance($class, $signer);
    $settings = new ReflectionProperty(LicenseConfig::class, 'settings');
    $original = $settings->getValue();
    $url = LicenseConfig::serverUrl();

    try {
        $settings->setValue(null, ['server_url' => $url, 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);
        markAppInstalled();
        createFakeModule('License', ['id' => TEST_MODULE_ID], true);

        try {
            expect(fn () => Module::disable('License'))->toThrow(RuntimeException::class, 'issuer recovery');
        } finally {
            deleteFakeModule('License');
        }

        foreach (['Dev', 'Reports', 'License'] as $name) {
            createFakeModule($name, ['id' => (string) Str::uuid(), 'availability' => 'central'], true);
        }

        withNonTestingEnvironment(function (): void {
            $middleware = new LicenseMiddleware;
            $request = Request::create('/api/license/health');
            $next = fn (): Response => new Response('OK');
            expect($middleware->handle($request, $next)->getStatusCode())->toBe(200)
                ->and($middleware->handle($request, $next, 'License')->getStatusCode())->toBe(200)
                ->and($middleware->handle(Request::create('/reports'), $next, 'Reports')->getStatusCode())->toBe(200);
            CoreServiceProvider::ensureModuleLicense('Modules\Dev\App\Console\Commands\ModuleMakeCommand');
            CoreServiceProvider::ensureModuleLicense('Modules\Reports\App\Jobs\ExportReports');
        });

        foreach ([null, 'License'] as $name) {
            License::query()->create(['key' => 'local-' . ($name ?? 'app'), 'is_module' => $name !== null, 'module_name' => $name]);
        }

        Http::fake();
        $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
        Http::assertNothingSent();
        config(['tenancy.enabled' => true]);
        createFakeModule('Orders', ['id' => TEST_MODULE_ID, 'availability' => 'tenant'], true);
        $tenant = new Tenant;
        $tenant->id = 7;
        $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
        $tenant->setRelation('domains', new Collection);

        tenancy()->run($tenant, function () use ($signer): void {
            expect(LicenseConfig::isIssuer())->toBeFalse()
                ->and(LicenseConfig::isIssuerFor('License'))->toBeFalse()
                ->and(License::isValidLicense())->toBeTrue()
                ->and(License::isValidLicense('Reports'))->toBeFalse()
                ->and(Module::hasRuntimeLicense('Reports'))->toBeFalse()
                ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue();

            withNonTestingEnvironment(function () use ($signer): void {
                $job = 'Modules\Orders\App\Jobs\ExportOrders';
                CoreServiceProvider::ensureModuleLicense($job);
                $signer->key = null;
                expect(License::isValidLicense())->toBeFalse()
                    ->and(fn () => CoreServiceProvider::ensureModuleLicense($job))->toThrow(RuntimeException::class, 'Orders');
            });
        });
        expect(License::isValidLicense('License'))->toBeFalse();
    } finally {
        $settings->setValue(null, $original);
    }
});

it('keeps issuer module coverage tied to the initialized instance across tenant reloads', function (): void {
    markAppInstalled();
    config(['tenancy.enabled' => true]);
    createFakeModule('Orders', ['id' => TEST_MODULE_ID, 'availability' => 'tenant'], true);
    createFakeModule('AdminTools', ['id' => (string) Str::uuid(), 'availability' => 'central'], true);
    License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'last_checked_at' => now()]));
    License::query()->create(signedAttributes([
        'key' => 'orders', 'is_module' => true, 'module_name' => 'Orders', 'status' => 'invalid', 'last_checked_at' => now(),
    ]));
    $createTenant = static fn (string $name): Tenant => Tenant::withoutEvents(fn (): Tenant => Tenant::query()->forceCreate([
        'user_id' => 1, 'name' => $name, 'email' => $name . '@example.test', 'status' => 'active',
        'config' => ['database' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]));
    $tenant = $createTenant('first');
    $other = $createTenant('second');
    $tenancy = tenancy();
    $tenancy->tenant = $tenant;

    try {
        $tenancy->initializeTenant();
        expect(LicenseConfig::isIssuerInstallation())->toBeFalse()
            ->and(License::isValidLicense())->toBeTrue()
            ->and(Module::hasRuntimeLicense('Orders'))->toBeFalse();

        app()->instance('Modules\License\App\Services\OfflineTokenSigner', new class
        {
            public function signIssuerChallenge(string $challenge): string
            {
                return sodium_crypto_sign_detached('core-issuer:' . $challenge, sodium_crypto_sign_secretkey(resolve('test.license.pair')));
            }
        });

        expect($tenant->refresh())->toBe($tenant)
            ->and(config('tenancy.current'))->toBe($tenant)
            ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue()
            ->and(Module::hasRuntimeLicense('AdminTools'))->toBeFalse()
            ->and(LicenseConfig::isIssuer())->toBeFalse();

        $fresh = $tenant->fresh();
        expect($fresh)->toBeInstanceOf(Tenant::class)->not->toBe($tenant);
        $tenancy->run($fresh, function () use ($fresh, $other): void {
            expect(tenancy()->tenant)->toBe($fresh)
                ->and(config('tenancy.current'))->toBe($fresh)
                ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue();

            resolve(TenantDatabaseContext::class)->run((string) $other->getKey(), function () use ($other): void {
                expect(tenancy()->tenant)->not->toBe($other)
                    ->and(tenancy()->tenant?->getKey())->toBe($other->getKey())
                    ->and(config('tenancy.current'))->toBe(tenancy()->tenant)
                    ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue();
            });
            expect(config('tenancy.current'))->toBe($fresh)
                ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue();
        });

        expect($tenancy->tenant)->toBe($tenant)
            ->and(config('tenancy.current'))->toBe($tenant)
            ->and(Module::hasRuntimeLicense('Orders'))->toBeTrue();

        foreach ([null, $tenant->getKey(), $other, $fresh] as $stale) {
            config(['tenancy.current' => $stale]);
            expect(Module::hasRuntimeLicense('Orders'))->toBeFalse()
                ->and(fn () => resolve(TenantDatabaseContext::class)->connection((string) $tenant->getKey()))
                ->toThrow(RuntimeException::class, __('core::tenancy.exceptions.context_initialization_failed'));
        }
    } finally {
        $tenancy->unsetTenant();
    }
});

it('rechecks queued module work when the worker processes each job', function (): void {
    markAppInstalled();
    createFakeModule('Reports', ['id' => TEST_MODULE_ID, 'availability' => 'tenant'], true);
    config(['tenancy.enabled' => false]);
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn([]);
    $job->shouldReceive('resolveQueuedJobClass')->andReturn('Modules\\Reports\\App\\Jobs\\ExportReports');
    $event = new JobProcessing('sync', $job);
    License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'last_checked_at' => now()]));
    $license = License::query()->create(signedAttributes([
        'key' => 'module', 'is_module' => true, 'module_name' => 'Reports', 'status' => 'valid',
        'purchase_at' => now(), 'last_checked_at' => now(),
    ]));

    withNonTestingEnvironment(function () use ($event, $license): void {
        event($event);
        $license->update(['status' => 'invalid']);
        expect(fn () => event($event))->toThrow(RuntimeException::class, 'Reports');
    });
});

it('keeps application maintenance commands available without a module license', function (): void {
    markAppInstalled();
    $this->artisan('list')->assertSuccessful();
    event(new CommandStarting('list', new ArrayInput([]), new NullOutput));
});

it('limits Livewire updates to the activation form after application access expires', function (): void {
    markAppInstalled();
    $page = $this->get(route('devanox.license.verify'))->assertOk();
    $html = (string) $page->getContent();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $activation = html_entity_decode($matches[1], ENT_QUOTES | ENT_SUBSTITUTE);
    $component = Livewire::test('core::about');
    $other = json_encode($component->snapshot, JSON_THROW_ON_ERROR);
    $endpoint = Livewire::getUpdateUri();

    withNonTestingEnvironment(function () use ($activation, $other, $endpoint): void {
        $updates = static fn (string $snapshot): array => ['snapshot' => $snapshot, 'updates' => [], 'calls' => []];
        $this->withSession(['_token' => 'test-csrf'])->withHeader('X-CSRF-TOKEN', 'test-csrf')->withHeader('X-Livewire', 'true')
            ->postJson($endpoint, ['components' => [$updates($activation)]])->assertOk();
        $this->postJson($endpoint, ['components' => [$updates($activation), $updates($other)]], ['Accept' => '*/*'])->assertForbidden();
    });
});

it('requires both licenses for wrapped work even when a module alone is valid', function (string $wrapper, string $origin): void {
    markAppInstalled();
    createFakeModule('Reports', ['id' => TEST_MODULE_ID, 'availability' => 'tenant'], true);
    config(['tenancy.enabled' => false]);
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn([$origin => 'Modules\\Reports\\App\\Export']);
    $job->shouldReceive('resolveQueuedJobClass')->andReturn($wrapper);
    $event = new JobProcessing('sync', $job);
    $license = License::query()->create(signedAttributes([
        'key' => 'module', 'is_module' => true, 'module_name' => 'Reports', 'status' => 'valid', 'last_checked_at' => now(),
    ]));
    withNonTestingEnvironment(function () use ($event, $license): void {
        expect(fn () => event($event))->toThrow(RuntimeException::class, 'Reports');
        License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'last_checked_at' => now()]));
        event($event);
        $license->refresh()->invalidate();
        expect(fn () => event($event))->toThrow(RuntimeException::class, 'Reports');
    });
})->with([
    [CallQueuedListener::class, 'displayName'],
    [SendQueuedNotifications::class, 'displayName'],
    [SendQueuedMailable::class, 'displayName'],
    [CallQueuedClosure::class, 'module_origin'],
]);

it('blocks licensed application jobs until application access is restored', function (): void {
    markAppInstalled();
    withNonTestingEnvironment(function (): void {
        $guard = CoreServiceProvider::ensureModuleLicense(...);
        expect(fn () => $guard('App\\Jobs\\Import\\ProcessImportRow'))->toThrow(RuntimeException::class);
        License::query()->create(signedAttributes(['key' => 'app', 'status' => 'valid', 'last_checked_at' => now()]));
        $guard('App\\Jobs\\Import\\ProcessImportRow');
    });
});

it('allows only the configured prefixed Livewire update endpoint and script on an unlicensed app', function (): void {
    markAppInstalled();
    Livewire::setUpdateRoute(static fn ($handler) => Route::post('portal/livewire/update', $handler));
    withNonTestingEnvironment(function (): void {
        $guard = new LicenseMiddleware;
        $next = static fn (): Response => new Response('ok');
        $request = Request::create('/portal/livewire/update', 'POST');
        expect($guard->handle($request, $next)->getStatusCode())->toBe(200)
            ->and($request->attributes->get(LicenseMiddleware::ACTIVATION_ONLY))->toBeTrue()
            ->and($guard->handle(Request::create('/livewire-fake/other'), $next)->isRedirect())->toBeTrue()
            ->and($guard->handle(Request::create(EndpointResolver::scriptPath()), $next)->getStatusCode())->toBe(200);
    });
});

it('identifies a queued closure by its originating module file', function (): void {
    markAppInstalled();
    $path = createFakeModule('ClosureModule', ['id' => TEST_MODULE_ID]);

    try {
        File::put($path . '/work.php', '<?php return static function (): void { throw new LogicException("executed"); };');
        $work = require $path . '/work.php';
        withNonTestingEnvironment(function () use ($work): void {
            expect(fn () => Queue::connection('sync')->push($work))
                ->toThrow(RuntimeException::class, 'ClosureModule');
        });
    } finally {
        cleanModulesDirectory();
    }
});

it('allows the exact recovery routes on the configured issuer host only', function (): void {
    markAppInstalled();
    Route::get('/api/license/health', static fn (): string => 'ok')->name('api.license.health');
    Route::getRoutes()->refreshNameLookups();
    $host = parse_url(LicenseConfig::serverUrl(), PHP_URL_HOST);
    config(['app.domain' => $host, 'tenancy.central_domains' => [$host, 'other.test']]);
    withNonTestingEnvironment(function () use ($host): void {
        $guard = new LicenseMiddleware;
        $next = static fn (): Response => new Response('ok');
        $handle = static fn (string $url, string $method = 'GET'): int => $guard->handle(Request::create($url, $method), $next)->getStatusCode();
        expect($handle("https://{$host}/api/license/health"))->toBe(200)
            ->and($handle("https://{$host}/login"))->toBe(200)
            ->and($handle("https://{$host}/api/license/health", 'DELETE'))->toBe(403)
            ->and($handle('https://other.test/api/license/health'))->toBe(403);
    });
});

it('refuses to enable modules without a valid app identifier on installed systems', function (): void {
    markAppInstalled();
    createFakeModule('NewModule', ['id' => TEST_MODULE_ID]);
    config(['app.id' => null]);

    try {
        expect(fn () => Module::enable('NewModule'))->toThrow(RuntimeException::class)
            ->and(Module::isEnabled('NewModule'))->toBeFalse();
    } finally {
        deleteFakeModule('NewModule');
    }
});

it('preserves non-module queued closures', function (): void {
    markAppInstalled();
    withNonTestingEnvironment(function (): void {
        Queue::connection('sync')->push(static function (): void {
            config(['test.queue_ran' => true]);
        });
        expect(config('test.queue_ran'))->toBeTrue();
    });
});

it('rejects work dispatched for another tenant before handling the job', function (): void {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn(['tenant_context' => '42']);
    $job->shouldNotReceive('resolveQueuedJobClass');
    expect(fn () => event(new JobProcessing('database', $job)))->toThrow(RuntimeException::class, __('core::tenancy.exceptions.context_mismatch'));
});

it('allows only requests matching the active tenant host when tenancy current is set', function (): void {
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::query()->forceCreate([
        'id' => 10,
        'user_id' => 1,
        'name' => 'Tenant 10',
        'email' => 'tenant10@example.com',
        'status' => 'active',
        'config' => ['database' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]);
    $tenant->domains()->create([
        'domain' => 't10',
        'status' => 'active',
    ]);

    config([
        'tenancy.enabled' => true,
        'tenancy.central_domains' => ['example.test'],
        'tenancy.current' => 10,
    ]);

    $tenancy = tenancy();
    $originalTenant = $tenancy->tenant;
    $tenancy->tenant = $tenant;

    try {
        $middleware = new InstallApp;
        $next = static fn (): Response => new Response('OK');

        expect($middleware->handle(Request::create('https://t10.example.test/dashboard'), $next)->getContent())
            ->toBe('OK');

        expect(fn (): SymfonyResponse => $middleware->handle(Request::create('https://other.example.test/dashboard'), $next))
            ->toThrow(NotFoundHttpException::class);
    } finally {
        $tenancy->tenant = $originalTenant;
        config(['tenancy.current' => null]);
    }
});

it('checks module context and enabled state for direct requests and queued work', function (string $availability, bool $central, bool $tenant): void {
    config(['tenancy.enabled' => true]);
    createFakeModule('Reports', ['id' => TEST_MODULE_ID, 'availability' => $availability], true);
    $request = Request::create('/reports');
    $handle = fn (): SymfonyResponse => (new LicenseMiddleware)->handle($request, fn (): Response => new Response('OK'), 'Reports');
    $work = fn () => CoreServiceProvider::ensureModuleLicense('Modules\Reports\App\Jobs\Export');

    try {
        foreach ([[$central, null], [$tenant, new Tenant], [$central, null]] as [$allowed, $context]) {
            tenancy()->tenant = $context;

            if ($allowed) {
                expect($handle()->getStatusCode())->toBe(200);
                $work();
            } else {
                expect($handle)->toThrow(NotFoundHttpException::class)
                    ->and($work)->toThrow(RuntimeException::class);
            }
        }

        config(['tenancy.enabled' => false]);
        expect($handle()->getStatusCode())->toBe(200);
        File::delete(Module::path('Reports', true, true));
        expect($handle)->toThrow(NotFoundHttpException::class)
            ->and($work)->toThrow(RuntimeException::class);
    } finally {
        tenancy()->tenant = null;
        deleteFakeModule('Reports');
    }
})->with([
    ['central', true, false],
    ['tenant', false, true],
    ['both', true, true],
]);
