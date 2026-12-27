<?php

declare(strict_types=1);

use Devanox\Core\Helpers\App;
use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    License::query()->delete();
    config(['app.url' => 'https://example.com']);
    config(['app.id' => TEST_APP_ID]);
    config(['app.version' => '1.0.0']);
});

function fakeVerifyResponse(array $body, int $status = 200): void
{
    Http::fake(fn () => Http::response(json_encode($body), $status, ['Content-Type' => 'application/json']));
}

it('always uses the read-only license server url ignoring config overrides', function (): void {
    config(['core.url.server' => 'https://evil.example.test']);
    fakeVerifyResponse([
        'status' => 'success',
        'data' => [
            ...signedResponse('lic-readonly')['data'],
            'status' => 'valid',
        ],
    ]);

    App::verifyLicense('lic-readonly');

    Http::assertSent(fn ($request): bool => $request->url() === LicenseConfig::serverUrl() . '/api/license/verify');
});

it('throws exception on failed verification response', function (): void {
    fakeVerifyResponse(['message' => 'Invalid license'], 422);

    expect(fn (): array => App::verifyLicense('key'))->toThrow(Exception::class, 'Invalid license');
});

it('throws exception on unsuccessful status response', function (): void {
    fakeVerifyResponse(['status' => 'error', 'message' => 'Bad request'], 200);

    expect(fn (): array => App::verifyLicense('key'))->toThrow(Exception::class, 'Bad request');
});

it('throws exception when response data is empty', function (): void {
    fakeVerifyResponse(['status' => 'success', 'data' => []], 200);

    expect(fn (): array => App::verifyLicense('key'))->toThrow(Exception::class);
});

it('creates a core license on successful verification', function (): void {
    fakeVerifyResponse([
        'status' => 'success',
        'data' => [
            ...signedResponse('license-id')['data'],
            'purchase_code' => 'PC123',
            'type' => 'extended',
            'purchase_at' => '2025-01-01 00:00:00',
            'support_until' => '2026-01-01 00:00:00',
            'status' => 'valid',
        ],
    ]);

    [$license, $response] = App::verifyLicense('license-id');

    expect($license)->toBeInstanceOf(License::class)
        ->and($license->key)->toBe('license-id')
        ->and($license->is_module)->toBeFalse()
        ->and($response->status)->toBe('success');
});

it('creates a module license on successful verification', function (): void {
    $moduleId = 'db9bcc1d-0b1a-4b60-9b2c-e660962fb7f8';
    createFakeModule('TestModule', ['id' => $moduleId]);
    fakeVerifyResponse([
        'status' => 'success',
        'data' => [
            ...signedResponse('module-license-id', $moduleId)['data'],
            'purchase_code' => 'PC456',
            'type' => 'regular',
            'purchase_at' => '2025-01-01 00:00:00',
            'support_until' => '2026-01-01 00:00:00',
            'status' => 'valid',
            'module' => ['id' => $moduleId, 'name' => 'TestModule'],
        ],
    ]);

    [$license, $response] = App::verifyLicense('module-license-id', $moduleId);

    expect($license)->toBeInstanceOf(License::class)
        ->and($license->key)->toBe('module-license-id')
        ->and($license->is_module)->toBeTrue()
        ->and($license->module_name)->toBe('TestModule')
        ->and($response->status)->toBe('success');
});

it('prefers local module name, updates existing license in place, and deactivates previous key', function (): void {
    License::query()->create([
        'key' => 'old-key',
        'status' => 'valid',
        'purchase_at' => now()->subMonth(),
        'is_module' => true,
        'module_name' => 'LocalFolder',
    ]);

    createFakeModule('LocalFolder', ['id' => TEST_MODULE_ID]);
    $token = signedTestCertificate('new-key', TEST_MODULE_ID, ['license_exp' => now()->addMonth()->timestamp, 'grace_until' => now()->addMonth()->addWeek()->timestamp]);
    $serverUrl = LicenseConfig::serverUrl();
    Http::fake([
        $serverUrl . '/api/license/verify' => Http::response(json_encode([
            'status' => 'success',
            'data' => [
                'id' => 'new-key', 'activation_id' => 1, 'uuid' => TEST_SUBJECT,
                'purchase_code' => 'PC789',
                'type' => 'regular',
                'purchase_at' => '2026-01-01 00:00:00',
                'support_until' => null,
                'expires_at' => now()->addMonth()->toISOString(),
                'grace_until' => now()->addMonth()->addWeek()->toISOString(),
                'status' => 'valid',
                'module' => ['id' => TEST_MODULE_ID, 'name' => 'Display Title'],
                'offline_token' => ['token' => $token],
            ],
        ]), 200, ['Content-Type' => 'application/json']),
        $serverUrl . '/api/license/deactivate' => Http::response(['status' => 'success'], 200),
    ]);

    [$license] = App::verifyLicense('new-key', TEST_MODULE_ID, 'LocalFolder');

    expect(License::query()->count())->toBe(1)
        ->and($license->key)->toBe('new-key')
        ->and($license->module_name)->toBe('LocalFolder')
        ->and($license->support_until)->toBeNull()
        ->and($license->expires_at?->toDateString())->toBe(now()->addMonth()->toDateString())
        ->and($license->grace_until?->toDateString())->toBe(now()->addMonth()->addWeek()->toDateString())
        ->and($license->signature)->toBe($token);

    Http::assertSent(fn ($request): bool => $request->url() === $serverUrl . '/api/license/deactivate'
        && $request['license'] === 'old-key'
        && $request['module_id'] === TEST_MODULE_ID);
});

it('preserves a different local module scope even with a shared display name', function (): void {
    createFakeModule('LocalFolder', ['id' => TEST_MODULE_ID]);
    License::query()->create([
        'key' => 'same-key',
        'status' => 'valid',
        'purchase_at' => now()->subMonth(),
        'is_module' => true,
        'module_name' => 'Old Display Name',
    ]);

    Http::fake([
        LicenseConfig::serverUrl() . '/api/license/verify' => Http::response(json_encode([
            'status' => 'success',
            'data' => [
                ...signedResponse('same-key', TEST_MODULE_ID)['data'],
                'status' => 'valid',
                'module' => ['id' => TEST_MODULE_ID, 'name' => 'Old Display Name'],
            ],
        ]), 200, ['Content-Type' => 'application/json']),
    ]);

    [$license] = App::verifyLicense('same-key', TEST_MODULE_ID, 'LocalFolder');

    expect(License::query()->count())->toBe(2)
        ->and($license->module_name)->toBe('LocalFolder');
});

it('verifies offline tokens across active and previous rollover public keys and ignores runtime config', function (): void {
    $oldPair = sodium_crypto_sign_keypair();
    $newPair = sodium_crypto_sign_keypair();
    $newPublicKey = base64_encode(sodium_crypto_sign_publickey($newPair));
    $previousKeys = [
        [
            'key_id' => 'kid-old',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($oldPair)),
        ],
    ];

    $sign = static function (string $kid, string $secretKey, array $payload): string {
        $encode = static fn (array $data): string => mb_rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $input = $encode(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => $kid]) . '.' . $encode($payload);

        return $input . '.' . mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($input, $secretKey)), '+/', '-_'), '=');
    };

    $basePayload = [
        'activation_id' => 1, 'key_hash' => hash('sha256', 'key'), 'sub' => TEST_SUBJECT, 'license_exp' => null, 'grace_until' => null,
        'product' => TEST_APP_ID,
        'module' => null,
        'domain' => 'example.com',
        'status' => 'active',
        'iat' => now()->timestamp,
        'exp' => now()->addDay()->timestamp,
    ];

    $oldToken = $sign('kid-old', sodium_crypto_sign_secretkey($oldPair), $basePayload);
    $newToken = $sign('kid-new', sodium_crypto_sign_secretkey($newPair), $basePayload);
    $expiredToken = $sign('kid-new', sodium_crypto_sign_secretkey($newPair), [...$basePayload, 'exp' => now()->subMinute()->timestamp]);
    $wrongDomainToken = $sign('kid-new', sodium_crypto_sign_secretkey($newPair), [...$basePayload, 'domain' => 'other.test']);

    // Public verifyOfflineToken ignores runtime config() overrides when LicenseConfig::PUBLIC_KEY is null
    config([
        'core.license.public_key' => $newPublicKey,
        'core.license.key_id' => 'kid-new',
        'core.license.previous_keys' => $previousKeys,
    ]);
    expect(App::verifyOfflineToken($newToken, TEST_APP_ID, null, 'example.com'))->toBeNull();

    // Direct crypto verification helper supports active and previous rollover public keys
    $verify = new ReflectionMethod(App::class, 'verifySignedTokenWithKeys');

    expect($verify->invoke(null, $oldToken, $newPublicKey, 'kid-new', $previousKeys, TEST_APP_ID, null, 'example.com'))->not->toBeNull()
        ->and($verify->invoke(null, $newToken, $newPublicKey, 'kid-new', $previousKeys, TEST_APP_ID, null, 'example.com'))->not->toBeNull()
        ->and($verify->invoke(null, $expiredToken, $newPublicKey, 'kid-new', $previousKeys, TEST_APP_ID, null, 'example.com'))->toBeNull()
        ->and($verify->invoke(null, $wrongDomainToken, $newPublicKey, 'kid-new', $previousKeys, TEST_APP_ID, null, 'example.com'))->toBeNull()
        ->and($verify->invoke(null, 'invalid.token', $newPublicKey, 'kid-new', $previousKeys, TEST_APP_ID, null, 'example.com'))->toBeNull();
});

it('covers offline token validation edge cases and deactivate failure fallback', function (): void {
    Http::fake(static fn (): never => throw new RuntimeException('network down'));
    expect(App::deactivateLicenseKey('any-key'))->toBeFalse();

    $pair = sodium_crypto_sign_keypair();
    $secretKey = sodium_crypto_sign_secretkey($pair);
    $publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
    $encode = static fn (string $raw): string => mb_rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $sign = static function (array $header, string $rawPayload) use ($encode, $secretKey): string {
        $input = $encode((string) json_encode($header, JSON_UNESCAPED_SLASHES)) . '.' . $encode($rawPayload);

        return $input . '.' . $encode(sodium_crypto_sign_detached($input, $secretKey));
    };

    $verify = new ReflectionMethod(App::class, 'verifySignedTokenWithKeys');
    $basePayload = [
        'activation_id' => 1, 'key_hash' => hash('sha256', 'key'), 'sub' => TEST_SUBJECT, 'license_exp' => null, 'grace_until' => null,
        'product' => TEST_APP_ID,
        'module' => TEST_MODULE_ID,
        'domain' => 'example.com',
        'status' => 'active',
        'iat' => now()->timestamp,
        'exp' => now()->addDay()->timestamp,
    ];

    $badBase64 = 'bad!.a.b';
    $remainderOneBase64 = 'a.b.c';
    $shortSig = $encode('{"alg":"EdDSA","typ":"CLV"}') . '.' . $encode('{}') . '.' . $encode('short');
    $wrongAlg = $sign(['alg' => 'HS256', 'typ' => 'CLV'], (string) json_encode($basePayload));
    $nonArrayPayload = $sign(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => 'k1'], '"not-an-object"');
    $futureIat = $sign(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => 'k1'], (string) json_encode([...$basePayload, 'iat' => now()->addHour()->timestamp]));
    $inactive = $sign(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => 'k1'], (string) json_encode([...$basePayload, 'status' => 'suspended']));
    $valid = $sign(['alg' => 'EdDSA', 'typ' => 'CLV', 'kid' => 'k1'], (string) json_encode($basePayload));

    expect($verify->invoke(null, $badBase64, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $remainderOneBase64, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $shortSig, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $wrongAlg, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $valid, base64_encode('bad'), 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $nonArrayPayload, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $futureIat, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $inactive, $publicKey, 'k1', []))->toBeNull()
        ->and($verify->invoke(null, $valid, $publicKey, 'k1', [], 'wrong-app'))->toBeNull()
        ->and($verify->invoke(null, $valid, $publicKey, 'k1', [], TEST_APP_ID, 'wrong-mod'))->toBeNull()
        ->and($verify->invoke(null, $valid, $publicKey, 'k1', [], TEST_APP_ID, TEST_MODULE_ID, 'example.com'))->not->toBeNull();
});

it('allows reusing the same license key across multiple modules without overwriting rows', function (): void {
    createFakeModule('ModuleOne', ['id' => TEST_MODULE_ID]);
    createFakeModule('ModuleTwo', ['id' => TEST_SUBJECT]);
    Http::fake(['*' => Http::sequence()->push(signedResponse('DEV-SHARED-MODULE-KEY', TEST_MODULE_ID))->push(signedResponse('DEV-SHARED-MODULE-KEY', TEST_SUBJECT))]);
    [$first] = App::verifyLicense('DEV-SHARED-MODULE-KEY', TEST_MODULE_ID, 'ModuleOne');
    [$second] = App::verifyLicense('DEV-SHARED-MODULE-KEY', TEST_SUBJECT, 'ModuleTwo');

    expect($first->id)->not->toBe($second->id)
        ->and($first->fresh()->module_name)->toBe('ModuleOne')
        ->and($second->fresh()->module_name)->toBe('ModuleTwo')
        ->and(License::query()->where('key', 'DEV-SHARED-MODULE-KEY')->count())->toBe(2);
});

it('keeps a shared domain seat until the last module changes keys', function (): void {
    createFakeModule('Reports', ['id' => TEST_MODULE_ID]);
    createFakeModule('Billing', ['id' => TEST_SUBJECT]);

    foreach (['Reports', 'Billing'] as $module) {
        License::query()->create([
            'key' => 'shared', 'status' => 'valid', 'purchase_at' => now(),
            'is_module' => true, 'module_name' => $module,
        ]);
    }

    Http::fake([
        LicenseConfig::serverUrl() . '/api/license/verify' => Http::sequence()->push(signedResponse('replacement-a', TEST_MODULE_ID))->push(signedResponse('replacement-b', TEST_SUBJECT)),
        LicenseConfig::serverUrl() . '/api/license/deactivate' => Http::response(['status' => 'success']),
    ]);

    App::verifyLicense('replacement-a', TEST_MODULE_ID, 'Reports');
    Http::assertSentCount(1);
    expect(License::query()->isModule('Billing')->firstOrFail()->key)->toBe('shared');

    App::verifyLicense('replacement-b', TEST_SUBJECT, 'Billing');
    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => $request->url() === LicenseConfig::serverUrl() . '/api/license/deactivate'
        && $request['license'] === 'shared' && $request['module_id'] === TEST_SUBJECT);
});

it('preserves the current seat when a replacement response cannot authorize access', function (array $data): void {
    $license = License::query()->create(signedAttributes([
        'key' => 'original', 'status' => 'valid', 'purchase_at' => now(), 'last_checked_at' => now(),
    ]));
    fakeVerifyResponse(['status' => 'success', 'data' => $data]);
    expect(fn (): array => App::verifyLicense('replacement'))->toThrow(Exception::class)
        ->and($license->refresh()->key)->toBe('original');
    Http::assertSentCount(1);
})->with([
    'malformed certificate' => [['status' => 'valid', 'offline_token' => ['token' => 'broken']]],
    'missing certificate' => [['status' => 'valid', 'uuid' => 'issuer-id']],
    'revoked' => [['status' => 'revoked']],
    'missing status' => [['message' => 'unexpected']],
]);

it('does not repurpose the application record when the issuer omits a module name', function (): void {
    License::query()->create(['key' => 'shared', 'is_module' => false]);
    fakeVerifyResponse(['status' => 'success', 'data' => ['status' => 'valid']]);

    expect(fn (): array => App::verifyLicense('shared', TEST_MODULE_ID))->toThrow(Exception::class)
        ->and(License::query()->isCore()->count())->toBe(1)
        ->and(License::query()->count())->toBe(1);
});

it('applies an explicit issuer denial only to the submitted key and module', function (): void {
    createFakeModule('Reports', ['id' => TEST_MODULE_ID]);
    createFakeModule('Billing', ['id' => TEST_SUBJECT]);

    foreach (['Reports', 'Billing'] as $name) {
        License::query()->create(signedAttributes([
            'key' => 'shared', 'module_name' => $name, 'is_module' => true, 'status' => 'valid',
            'purchase_at' => now(), 'last_checked_at' => now(),
        ]));
    }

    fakeVerifyResponse(['status' => 'error', 'message' => 'Revoked'], 403);
    expect(fn (): array => App::verifyLicense('different', TEST_MODULE_ID, 'Reports'))->toThrow(Exception::class, 'Revoked')
        ->and(License::isValidLicense('Reports'))->toBeTrue()
        ->and(fn (): array => App::verifyLicense('shared', TEST_MODULE_ID, 'Reports'))->toThrow(Exception::class, 'Revoked')
        ->and(License::isValidLicense('Reports'))->toBeFalse()
        ->and(License::isValidLicense('Billing'))->toBeTrue();
});

it('invalidates a rejected application key without changing a module with the same key', function (): void {
    foreach ([null, 'Reports'] as $name) {
        License::query()->create(signedAttributes([
            'key' => 'same', 'module_name' => $name, 'is_module' => $name !== null, 'status' => 'valid',
            'purchase_at' => now(), 'last_checked_at' => now(),
        ]));
    }

    fakeVerifyResponse(['status' => 'error', 'message' => 'Unknown key'], 404);
    expect(fn (): array => App::verifyLicense('same'))->toThrow(Exception::class)
        ->and(License::isValidLicense())->toBeFalse()
        ->and(License::isValidLicense('Reports'))->toBeTrue();
});

it('rejects incomplete or inconsistent response metadata even with a valid certificate', function (string $field, mixed $value): void {
    $response = signedResponse('candidate');

    if ($value === 'omit') {
        unset($response['data'][$field]);
    } else {
        $response['data'][$field] = $value;
    }

    fakeVerifyResponse($response);
    expect(fn (): array => App::verifyLicense('candidate'))->toThrow(Exception::class)
        ->and(License::query()->count())->toBe(0);
})->with([
    ['activation_id', 'omit'], ['activation_id', null], ['activation_id', 2], ['uuid', TEST_MODULE_ID],
    ['domain', 'other.test'], ['product', ['id' => TEST_MODULE_ID]], ['module_id', TEST_MODULE_ID],
]);

it('invalidates released seats and leaves the scheduler idle until explicit activation', function (): void {
    $license = License::query()->create(signedAttributes(['key' => 'release', 'status' => 'valid', 'last_checked_at' => now()]));
    Http::fakeSequence()->push([], 503)->push(['status' => 'success']);
    expect(App::deactivateLicenseKey('release'))->toBeFalse()->and($license->refresh()->isValid())->toBeTrue()
        ->and(App::deactivateLicenseKey('release'))->toBeTrue()->and($license->refresh()->isValid())->toBeFalse()
        ->and($license->needsRefresh())->toBeFalse();
    $this->artisan('devanox:license-check', ['--force' => true])->assertSuccessful();
    Http::assertSentCount(2);
});

it('fails before contacting the issuer with malformed installation identifiers', function (mixed $appId, mixed $moduleId): void {
    config(['app.id' => $appId]);
    Http::fake();
    expect(fn (): array => App::verifyLicense('unsubmitted', $moduleId))->toThrow(Exception::class);
    Http::assertNothingSent();
})->with([[null, null], ['invalid', null], [TEST_APP_ID, 123]]);

it('can restrict but never expand the pinned trust set and rechecks deadlines within a request', function (): void {
    $token = signedTestCertificate('scope');
    $pin = LicenseConfig::publicKey();
    $mode = new ReflectionProperty(app(), 'isRunningInConsole');
    $console = $mode->getValue(app());

    try {
        $mode->setValue(app(), false);
        expect(LicenseConfig::trustsSigner('test', $pin))->toBeTrue()
            ->and(LicenseConfig::isIssuerFor(null))->toBeFalse()
            ->and(LicenseConfig::isIssuerFor('License'))->toBeFalse()
            ->and(App::verifyOfflineToken($token, allowedKeys: ['test' => $pin]))->toBeArray()
            ->and(App::verifyOfflineToken($token, allowedKeys: ['test' => 'wrong']))->toBeNull()
            ->and(App::verifyOfflineToken($token, expectedDomain: 'other.test'))->toBeNull();
        $this->travel(1)->day();
        expect(App::verifyOfflineToken($token))->toBeNull();
    } finally {
        $mode->setValue(app(), $console);
    }
});

it('rejects certificates without a key id before signature selection', function (): void {
    $header = mb_rtrim(strtr(base64_encode('{"alg":"EdDSA","typ":"CLV"}'), '+/', '-_'), '=');
    [, $payload, $signature] = explode('.', signedTestCertificate('incomplete'));
    expect(App::verifyOfflineToken("{$header}.{$payload}.{$signature}"))->toBeNull();
});

it('requires both the exact issuer handover and possession of its key without changing client trust', function (): void {
    $token = signedTestCertificate('original');
    $pair = sodium_crypto_sign_keypair();
    $key = base64_encode(sodium_crypto_sign_publickey($pair));
    $proof = base64_encode(sodium_crypto_sign_detached(
        LicenseConfig::issuerAuthorizationMessage('prepared', $key),
        sodium_crypto_sign_secretkey(resolve('test.license.pair')),
    ));
    $issuer = new class($pair, $key, $proof)
    {
        public function __construct(public string $pair, public string $key, public string $proof) {}

        public function signIssuerChallenge(string $challenge): string
        {
            return sodium_crypto_sign_detached('core-issuer:' . $challenge, sodium_crypto_sign_secretkey($this->pair));
        }

        /** @return array{key_id:string,public_key:string,authorization:string} */
        public function issuerAuthorization(): array
        {
            return ['key_id' => 'prepared', 'public_key' => $this->key, 'authorization' => $this->proof];
        }
    };
    app()->instance('Modules\License\App\Services\OfflineTokenSigner', $issuer);

    expect(LicenseConfig::isIssuerFor(null))->toBeTrue()
        ->and(LicenseConfig::isIssuerFor('Reports'))->toBeFalse()
        ->and(LicenseConfig::trustsSigner('prepared', $key))->toBeFalse()
        ->and(LicenseConfig::authorizesIssuer('substituted', $key, $proof))->toBeFalse()
        ->and(LicenseConfig::authorizesIssuer('prepared', $key, 'invalid'))->toBeFalse()
        ->and(App::verifyIssuerToken($token, 'prepared', $key, $proof, null, null, null))->toBeNull()
        ->and(App::verifyIssuerToken($token, 'prepared', $key, '', null, null, null))->toBeNull()
        ->and(App::verifyOfflineToken($token))->toBeArray();
    $next = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    $signature = base64_encode(sodium_crypto_sign_detached(
        LicenseConfig::issuerAuthorizationMessage('second', $next),
        sodium_crypto_sign_secretkey($pair),
    ));
    $chain = LicenseConfig::issuerAuthorization('prepared', $key, $proof, $signature);
    expect(LicenseConfig::authorizesIssuer('second', $next, $chain))->toBeTrue()
        ->and(LicenseConfig::authorizesIssuer('second', $next, $signature))->toBeFalse()
        ->and(LicenseConfig::authorizesIssuer('second', $next, str_replace('prepared', 'other', $chain)))->toBeFalse()
        ->and(LicenseConfig::authorizesIssuer('second', $next, $chain . ':extra'))->toBeFalse()
        ->and(LicenseConfig::authorizesIssuer('second', $key, $chain))->toBeFalse()
        ->and(LicenseConfig::trustsSigner('second', $next))->toBeFalse();

    $issuer->pair = sodium_crypto_sign_keypair();
    expect(LicenseConfig::isIssuerFor(null))->toBeFalse();
});
