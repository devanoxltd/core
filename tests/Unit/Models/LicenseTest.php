<?php

declare(strict_types=1);

use Devanox\Core\Models\License;
use Devanox\Core\Models\Tenant;
use Devanox\Core\Support\LicenseConfig;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

use function Devanox\Core\Helpers\tenancy;

beforeEach(function (): void {
    License::query()->delete();
});

it('validates a core license', function (): void {
    $license = new License(signedAttributes([
        'key' => 'valid-core-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => false,
    ]));

    expect($license->isValid())->toBeTrue()
        ->and($license->hasActiveSupport())->toBeTrue();
});

it('invalidates a license with missing key', function (): void {
    $license = new License([
        'key' => '',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
    ]);

    expect($license->isValid())->toBeFalse();
});

it('invalidates a license with invalid status', function (): void {
    $license = new License([
        'key' => 'invalid-key',
        'status' => 'invalid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
    ]);

    expect($license->isValid())->toBeFalse();
});

it('invalidates a license without purchase date', function (): void {
    $license = new License([
        'key' => 'no-purchase-key',
        'status' => 'valid',
        'purchase_at' => null,
        'support_until' => now()->addYear(),
    ]);

    expect($license->isValid())->toBeFalse();
});

it('allows a license without support date', function (): void {
    $license = new License(signedAttributes([
        'key' => 'no-support-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => null,
        'last_checked_at' => now(),
    ]));

    expect($license->isValid())->toBeTrue()
        ->and($license->hasActiveSupport())->toBeFalse();
});

it('invalidates an expired license and honors grace_until', function (): void {
    $expired = new License(signedAttributes([
        'key' => 'expired-license-key',
        'status' => 'valid',
        'purchase_at' => now()->subYear(),
        'expires_at' => now()->subDay(),
        'last_checked_at' => now(),
    ]));

    $inGrace = new License(signedAttributes([
        'key' => 'grace-license-key',
        'status' => 'valid',
        'purchase_at' => now()->subYear(),
        'expires_at' => now()->subDay(),
        'grace_until' => now()->addDays(3),
        'last_checked_at' => now(),
    ]));

    expect($expired->isValid())->toBeFalse()
        ->and($inGrace->isValid())->toBeTrue();
});

it('ignores runtime config overrides for offline grace days and public key', function (): void {
    $keypair = sodium_crypto_sign_keypair();
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keypair));
    $secretKey = sodium_crypto_sign_secretkey($keypair);
    $encode = static fn (array $data): string => mb_rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    $input = $encode(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => 'test-kid-1']) . '.' . $encode([
        'product' => config('app.id'),
        'module' => null,
        'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
        'status' => 'active',
        'iat' => now()->timestamp,
        'exp' => now()->addDay()->timestamp,
    ]);
    $forgedToken = $input . '.' . mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($input, $secretKey)), '+/', '-_'), '=');

    config([
        'core.license.offline_grace_days' => 999,
        'core.license.public_key' => $publicKey,
        'core.license.key_id' => 'test-kid-1',
    ]);

    $stale = new License([
        'key' => 'stale-key',
        'status' => 'valid',
        'purchase_at' => now()->subMonth(),
        'last_checked_at' => now()->subDays(2),
    ]);

    $fresh = new License([
        'key' => 'fresh-key',
        'status' => 'valid',
        'purchase_at' => now()->subMonth(),
        'last_checked_at' => now()->subHours(12),
    ]);

    $forged = new License([
        'key' => 'forged-key',
        'status' => 'valid',
        'purchase_at' => now()->subMonth(),
        'last_checked_at' => now()->subHours(1),
        'signature' => $forgedToken,
    ]);

    expect($stale->isValid())->toBeFalse()
        ->and($fresh->isValid())->toBeFalse()
        ->and($forged->isValid())->toBe(LicenseConfig::publicKey() === null);
});

it('normalizes previous keys in LicenseConfig and checks offline signature helper', function (): void {
    $normalize = new ReflectionMethod(LicenseConfig::class, 'normalizePreviousKeys');

    expect($normalize->invoke(null, 'not-an-array'))->toBe([])
        ->and($normalize->invoke(null, [
            'not-an-entry',
            ['key_id' => '', 'public_key' => 'pk'],
            ['key_id' => 'k1', 'public_key' => 'pk-1'],
        ]))->toBe([['key_id' => 'k1', 'public_key' => 'pk-1']]);

    $license = new License([
        'key' => 'mod-signed',
        'status' => 'valid',
        'is_module' => true,
        'module_name' => 'MissingMod',
        'purchase_at' => now(),
        'signature' => 'invalid.token.sig',
    ]);

    expect($license->isValid())->toBeFalse();
});

it('detects expired support', function (): void {
    $license = new License(signedAttributes([
        'key' => 'expired-key',
        'status' => 'valid',
        'purchase_at' => now()->subYears(2),
        'support_until' => now()->subDay(),
        'last_checked_at' => now(),
    ]));

    expect($license->isValid())->toBeTrue()
        ->and($license->hasActiveSupport())->toBeFalse();
});

it('scopes query to core licenses', function (): void {
    License::query()->create([
        'key' => 'core-key',
        'is_module' => false,
    ]);

    License::query()->create([
        'key' => 'module-key',
        'is_module' => true,
        'module_name' => 'TestModule',
    ]);

    expect(License::query()->isCore()->count())->toBe(1)
        ->and(License::query()->isCore()->first()?->key)->toBe('core-key');
});

it('scopes query to module licenses', function (): void {
    License::query()->create([
        'key' => 'core-key',
        'is_module' => false,
    ]);

    License::query()->create([
        'key' => 'module-key',
        'is_module' => true,
        'module_name' => 'TestModule',
    ]);

    expect(License::query()->isModule('TestModule')->count())->toBe(1)
        ->and(License::query()->isModule('TestModule')->first()?->key)->toBe('module-key');
});

it('checks static valid license helper for core', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'core-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => false,
    ]));

    expect(License::isValidLicense())->toBeTrue();
});

it('checks static valid license helper for module', function (): void {
    License::query()->create(signedAttributes([
        'key' => 'module-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => true,
        'module_name' => 'TestModule',
    ]));

    expect(License::isValidLicense('TestModule'))->toBeTrue()
        ->and(License::isValidLicense('MissingModule'))->toBeFalse();
});

it('casts boolean and datetime attributes', function (): void {
    $license = License::query()->create([
        'key' => 'cast-key',
        'is_module' => '1',
        'update_notification' => '0',
        'purchase_at' => '2025-01-01 00:00:00',
        'support_until' => '2025-12-31 23:59:59',
    ]);

    expect($license->is_module)->toBeTrue()
        ->and($license->update_notification)->toBeFalse()
        ->and($license->purchase_at)->toBeInstanceOf(Carbon::class)
        ->and($license->support_until)->toBeInstanceOf(Carbon::class);
});

it('requests a fresh certificate when the stored signature cannot be verified', function (): void {
    $license = new License(['signature' => 'invalid.token.signature', 'last_checked_at' => now()]);

    expect($license->needsRefresh())->toBeTrue();
});

it('binds signed access to the exact application or installed module and canonical domain', function (): void {
    createFakeModule('Reports', ['id' => TEST_MODULE_ID]);
    $license = new License(signedAttributes(['key' => 'module', 'status' => 'valid', 'last_checked_at' => now(), 'is_module' => true, 'module_name' => 'Reports']));
    $license->signature = signedTestCertificate('module', TEST_MODULE_ID, ['domain' => '::1']);
    config(['app.url' => 'https://[0:0:0:0:0:0:0:1]']);
    expect($license->isValid())->toBeTrue();
    config(['app.url' => 'https://[::1]']);
    $license->module_name = 'Missing';
    expect($license->isValid())->toBeFalse();
    $license->is_module = false;
    expect($license->isValid())->toBeFalse();
    $license->is_module = true;
    $license->module_name = 'Reports';
    config(['app.id' => null]);
    expect($license->isValid())->toBeFalse();
});

it('rejects unsigned records even immediately after an online check', function (): void {
    $license = new License(['key' => 'untrusted', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now()]);
    expect($license->isValid())->toBeFalse()
        ->and($license->acceptsVerification((object) ['status' => 'valid']))->toBeFalse();
});

it('exposes only signed features up to the exact seven day cutoff', function (): void {
    $this->freezeTime();
    $record = new License(signedAttributes([
        'key' => 'signed', 'last_checked_at' => now(), 'status' => 'valid',
        'signature' => signedTestCertificate('signed', null, [
            'product' => mb_strtoupper(TEST_APP_ID), 'sub' => mb_strtoupper(TEST_SUBJECT),
            'features' => ['sso', 'updates'], 'exp' => now()->addDays(7)->timestamp,
        ]),
    ]));
    $this->travel(604799)->seconds();
    expect($record->verifiedFeatures())->toBe(['sso', 'updates']);
    $this->travel(1)->second();
    expect($record->isValid())->toBeFalse()->and($record->verifiedFeatures())->toBe([]);
});

it('rejects signed claims outside the scope or offline window', function (string $claim, mixed $value): void {
    $record = new License(signedAttributes([
        'key' => 'cert', 'last_checked_at' => now(), 'status' => 'valid',
        'signature' => signedTestCertificate('cert', null, [
            'features' => ['updates'], $claim => $value === 'late' ? now()->addDays(7)->addSecond()->timestamp : $value,
        ]),
    ]));
    expect($record->isValid())->toBeFalse()->and($record->verifiedFeatures())->toBe([]);
})->with([
    ['product', 'bad-id'], ['grace_until', false], ['exp', 'late'], ['ttl_days', null], ['ttl_days', 366], ['ttl_days', 0], ['ttl_days', '30'], ['activation_id', null], ['activation_id', 2], ['activation_id', '1'],
    ['status', 'suspended'], ['sub', TEST_APP_ID], ['module', TEST_APP_ID], ['product', TEST_SUBJECT],
    ['domain', 'different.test'], ['iat', 'invalid'], ['key_hash', hash('sha256', 'other')],
]);

it('allows exactly one local license per normalized scope', function (): void {
    foreach ([null, 'Reports'] as $name) {
        $attributes = ['is_module' => $name !== null, 'module_name' => $name, 'key' => 'one'];
        License::query()->create($attributes);
        expect(fn () => License::query()->create([...$attributes, 'key' => 'two', 'module_name' => mb_strtolower($name ?? '')]))
            ->toThrow(UniqueConstraintViolationException::class);
    }
});

it('recreates the verifier schema after rolling back the fresh installation', function (): void {
    $connection = (new License)->getConnection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_01_01_000000_create_licenses_table.php';
    $migration->down();

    expect($connection->getSchemaBuilder()->hasTable('licenses'))->toBeFalse();
    $migration->up();
    expect($connection->getSchemaBuilder()->hasColumns('licenses', ['license_scope', 'revision', 'activation_id', 'refresh_after']))->toBeTrue();
});

it('refreshes a valid short certificate before the last hourly check', function (): void {
    $this->travelTo(today('UTC')->setTime(12, 30));
    $record = new License(signedAttributes(['key' => 'short', 'last_checked_at' => now(), 'status' => 'valid']));
    $this->travel(23)->hours();
    expect($record->isValid())->toBeTrue()->and($record->needsRefresh())->toBeTrue();
});

it('does not repeat a routine check after a late success or a deadline-capped response', function (): void {
    signedTestCertificate('late');
    $this->travelTo(today('UTC')->setHour(License::verificationHour())->addMinutes(10));
    $record = new License(signedAttributes([
        'key' => 'late', 'status' => 'valid', 'last_checked_at' => now(),
        'signature' => signedTestCertificate('late', null, ['exp' => now()->addMinutes(40)->timestamp]),
    ]));
    expect($record->needsRefresh())->toBeFalse();
    $record->signature = signedTestCertificate('late', null, ['exp' => now()->addDays(7)->timestamp]);
    $this->travelTo(now('UTC')->addDay()->startOfHour()->subSecond());
    expect($record->needsRefresh())->toBeFalse();
    $this->travel(1)->second();
    expect($record->needsRefresh())->toBeTrue();
});

it('checks the installation certificate against the central URL while a tenant is active', function (): void {
    $license = new License(signedAttributes(['key' => 'installation', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now(), 'is_module' => false]));
    $tenant = new Tenant;
    $tenant->id = 7;
    $tenant->config = ['database' => ['driver' => 'sqlite', 'database' => ':memory:']];
    $tenant->setRelation('domains', new Collection);

    tenancy()->run($tenant, function () use ($license): void {
        expect($license->isValid())->toBeTrue();
    });
});

it('upgrades existing licenses without losing their scope or inventing certificate claims', function (): void {
    $connection = (new License)->getConnection();
    expect($connection->getDriverName())->toBe('sqlite')->and($connection->getDatabaseName())->toBe(':memory:');
    $schema = $connection->getSchemaBuilder();
    $schema->drop('licenses');
    $schema->create('licenses', static function (Blueprint $table): void {
        $table->id();
        $table->string('key');
        $table->boolean('is_module');
        $table->string('module_name')->nullable();
    });
    $connection->table('licenses')->insert(['key' => 'legacy', 'is_module' => true, 'module_name' => 'Reports']);
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_26_155233_add_verification_state_to_licenses_table.php';
    $migration->up();
    $migration->up();

    $record = $connection->table('licenses')->first();
    expect($record->key)->toBe('legacy')->and($record->license_scope)->toBe('reports')
        ->and($record->revision)->toBe(0)->and($record->activation_id)->toBeNull()
        ->and($record->license_uuid)->toBeNull()->and($record->refresh_failures)->toBe(0);
    expect(fn () => $connection->table('licenses')->insert(['key' => 'other', 'is_module' => true, 'module_name' => 'reports']))
        ->toThrow(UniqueConstraintViolationException::class);
});
