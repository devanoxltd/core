<?php

declare(strict_types=1);

use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    License::query()->delete();
});

it('validates a core license', function (): void {
    $license = new License([
        'key' => 'valid-core-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => false,
    ]);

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
    $license = new License([
        'key' => 'no-support-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => null,
        'last_checked_at' => now(),
    ]);

    expect($license->isValid())->toBeTrue()
        ->and($license->hasActiveSupport())->toBeFalse();
});

it('invalidates an expired license and honors grace_until', function (): void {
    $expired = new License([
        'key' => 'expired-license-key',
        'status' => 'valid',
        'purchase_at' => now()->subYear(),
        'expires_at' => now()->subDay(),
        'last_checked_at' => now(),
    ]);

    $inGrace = new License([
        'key' => 'grace-license-key',
        'status' => 'valid',
        'purchase_at' => now()->subYear(),
        'expires_at' => now()->subDay(),
        'grace_until' => now()->addDays(3),
        'last_checked_at' => now(),
    ]);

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
        ->and($fresh->isValid())->toBeTrue()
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
    $verify = new ReflectionMethod($license, 'verifyValidity');

    expect($verify->invoke($license, 'configured-public-key', 1))->toBeFalse();
});

it('detects expired support', function (): void {
    $license = new License([
        'key' => 'expired-key',
        'status' => 'valid',
        'purchase_at' => now()->subYears(2),
        'support_until' => now()->subDay(),
        'last_checked_at' => now(),
    ]);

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
    License::query()->create([
        'key' => 'core-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => false,
    ]);

    expect(License::isValidLicense())->toBeTrue();
});

it('checks static valid license helper for module', function (): void {
    License::query()->create([
        'key' => 'module-key',
        'status' => 'valid',
        'purchase_at' => now(),
        'support_until' => now()->addYear(),
        'last_checked_at' => now(),
        'is_module' => true,
        'module_name' => 'TestModule',
    ]);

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
    $settings = new ReflectionProperty(LicenseConfig::class, 'settings');
    $original = $settings->getValue();
    $pair = sodium_crypto_sign_keypair();
    config(['app.id' => 'demo', 'app.url' => 'https://[0:0:0:0:0:0:0:1]']);
    createFakeModule('Reports', ['id' => 'reports']);
    $encode = static fn (string $value): string => mb_rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $input = $encode('{"alg":"EdDSA","typ":"CLV","kid":"test"}') . '.' . $encode(json_encode([
        'product' => 'demo', 'module' => 'reports', 'domain' => '::1', 'status' => 'active', 'exp' => now()->addDay()->timestamp,
    ], JSON_THROW_ON_ERROR));
    $license = new License([
        'key' => 'module', 'status' => 'valid', 'purchase_at' => now(), 'is_module' => true, 'module_name' => 'Reports',
        'signature' => $input . '.' . $encode(sodium_crypto_sign_detached($input, sodium_crypto_sign_secretkey($pair))),
    ]);

    try {
        $settings->setValue(null, ['public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'key_id' => 'test']);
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
    } finally {
        $settings->setValue(null, $original);
    }
});
