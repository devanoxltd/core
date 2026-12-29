<?php

declare(strict_types=1);

use Devanox\Core\Helpers\InstallerInfo;
use Devanox\Core\Models\License;
use Devanox\Core\Support\Module;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Livewire\trigger;

beforeEach(function (): void {
    $this->installedFile = storage_path('installed');

    if (file_exists($this->installedFile)) {
        File::delete($this->installedFile);
    }

    $this->installFile = InstallerInfo::filePath();

    if (File::exists($this->installFile)) {
        File::delete($this->installFile);
    }

    License::query()->delete();
    Cache::flush();
});

afterEach(function (): void {
    if (file_exists($this->installedFile)) {
        File::delete($this->installedFile);
    }

    if (File::exists($this->installFile)) {
        File::delete($this->installFile);
    }
});

it('renders install livewire component', function (): void {
    $this->get('/install')->assertOk()->assertSee('Devanox Installer');

    Livewire::test('core::install')
        ->assertSet('activeStep', 'home')
        ->assertSet('nextStep', 'requirements')
        ->assertSeeHtml('wire:click="goToStep(\'requirements\')"');
});

it('can navigate steps in install component', function (): void {
    Livewire::test('core::install')
        ->call('goToStep', 'requirements')
        ->assertSet('activeStep', 'requirements')
        ->assertSet('nextStep', null)
        ->dispatch('stepReady', step: 'requirements')
        ->assertSet('nextStep', 'permissions')
        ->dispatch('unsetNextStep')
        ->assertSet('nextStep', null);
});

it('can finish installation', function (): void {
    config(['app.version' => '1.0.0']);
    $this->artisan('config:clear');

    InstallerInfo::setStatus(InstallerInfo::ADMIN_CREATED);
    Livewire::test('core::install')
        ->call('finish')
        ->assertRedirect(route('login'));

    expect(file_exists(storage_path('installed')))->toBeTrue();
    expect(InstallerInfo::getStatus())->toBe(InstallerInfo::COMPLETED);
});

it('renders license livewire component', function (): void {
    $this->get(route('devanox.license.verify'))->assertOk()->assertSee('License Activation');
});

it('activates license via livewire component', function (): void {
    Http::fake([
        '*' => Http::response(json_encode([
            'status' => 'success',
            'data' => [
                ...signedResponse('valid-key')['data'],
                'purchase_code' => 'PC123',
                'type' => 'regular',
                'purchase_at' => '2025-01-01 00:00:00',
                'support_until' => '2026-01-01 00:00:00',
                'status' => 'valid',
            ],
        ]), 200, ['Content-Type' => 'application/json']),
    ]);

    Livewire::test('core::license')
        ->set('licenseKey', 'valid-key')
        ->call('activate')
        ->assertHasNoErrors();

    expect(License::query()->where('key', 'valid-key')->exists())->toBeTrue();
});

it('shows error on invalid license activation', function (): void {
    config(['app.id' => TEST_APP_ID]);
    Http::fake([
        '*' => Http::response(json_encode([
            'status' => 'error',
            'message' => 'Invalid license key format',
        ]), 400, ['Content-Type' => 'application/json']),
    ]);

    Livewire::test('core::license')
        ->set('licenseKey', 'invalid-key')
        ->call('activate')
        ->assertHasErrors(['licenseKey'])
        ->assertSee('Invalid license key format');
});

it('redirects from license component if already activated', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'valid-license',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
    ]));

    // We mock the cache since isLicenseValid checks cache, but since we created it, it might not be cached.
    // Actually the helper uses License::isValidLicense which checks db if not cached.
    Livewire::test('core::license')
        ->assertRedirect(route('login'));
});

it('rechecks activation when an old license form submits after activation', function (): void {
    Http::fake();
    $component = Livewire::test('core::license')->set('licenseKey', 'stale');
    License::query()->create(signedAttributes([
        'key' => 'current', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now(),
    ]));
    $component->call('activate')->assertRedirect(route('login'));
    Http::assertNothingSent();
});

it('cannot skip the setup sequence or replay installer actions after completion', function (): void {
    Livewire::test('core::install')->call('goToStep', 'admin')->assertForbidden();
    Livewire::test('core::install')->call('finish')->assertForbidden();
    expect(File::exists(storage_path('installed')))->toBeFalse();
    $page = Livewire::test('core::install');
    File::put(storage_path('installed'), '');
    $page->call('goToStep', 'requirements')->assertNotFound();
});

it('enforces module availability and runtime licenses on verified Livewire snapshots', function (): void {
    $moduleName = 'GatedSnapshot';
    createFakeModule($moduleName, ['id' => TEST_MODULE_ID, 'availability' => 'both'], true);
    $installed = storage_path('installed');
    $environment = app()->environment();

    try {
        File::put($installed, '');
        app()->instance('env', 'local');

        $event = new HttpException(403);
        expect(fn () => trigger('snapshot-verified', [
            'memo' => ['tenant_context' => null, 'name' => 'gated-snapshot::widget'],
        ]))->toThrow($event::class);

        $moduleDir = Module::path($moduleName, true);
        File::put($moduleDir . '/Config/config.php', "<?php return ['id' => '" . TEST_MODULE_ID . "', 'availability' => 'tenant'];");
        Module::clearCache();

        expect(fn () => trigger('snapshot-verified', [
            'memo' => ['tenant_context' => null, 'name' => 'gated-snapshot::widget'],
        ]))->toThrow(NotFoundHttpException::class);
    } finally {
        app()->instance('env', $environment);
        File::delete($installed);
        deleteFakeModule($moduleName);
    }
});
