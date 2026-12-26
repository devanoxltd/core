<?php

declare(strict_types=1);

use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Devanox\Core\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

pest()->extend(TestCase::class)
    ->beforeEach(function (): void {
        Str::createRandomStringsNormally();
        Str::createUuidsNormally();
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        Sleep::fake();

        $this->freezeTime();
    })
    ->in(__DIR__);

pest()->project()->github('devanoxltd/core');

if (! isset($_SERVER['TEST_TOKEN'])) {
    $tempPath = __DIR__ . '/temp/storage-' . getmypid();

    if (is_dir($tempPath)) {
        (new Filesystem)->cleanDirectory($tempPath);
    }
}

if (! function_exists('createFakeModule')) {
    /**
     * Create a fake module directory structure in the workbench.
     *
     * @param  array<string, mixed>  $config
     */
    function createFakeModule(string $name, array $config = [], bool $enabled = false, ?array $directories = null): string
    {
        $modulePath = Module::path($name, true);

        if (! is_dir($modulePath)) {
            mkdir($modulePath, 0o755, true);
        }

        $configPath = $modulePath . DIRECTORY_SEPARATOR . 'Config';

        if (! is_dir($configPath)) {
            mkdir($configPath, 0o755, true);
        }

        file_put_contents($configPath . DIRECTORY_SEPARATOR . 'config.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");

        if ($enabled) {
            file_put_contents($modulePath . DIRECTORY_SEPARATOR . 'enable', '');
        }

        if ($directories !== null) {
            foreach ($directories as $directory) {
                $path = $modulePath . DIRECTORY_SEPARATOR . $directory;

                if (! is_dir($path)) {
                    mkdir($path, 0o755, true);
                }
            }
        }

        Module::clearCache();

        return $modulePath;
    }
}

if (! function_exists('deleteFakeModule')) {
    function deleteFakeModule(string $name): void
    {
        $modulePath = Module::path($name, true);

        if (is_dir($modulePath)) {
            File::deleteDirectory($modulePath);
        }

        Module::clearCache();
    }
}

if (! function_exists('cleanModulesDirectory')) {
    function cleanModulesDirectory(): void
    {
        $modulesPath = base_path(config('core.module_path', Module::MODULES_PATH));

        if (is_dir($modulesPath)) {
            File::deleteDirectory($modulesPath);
        }

        Module::clearCache();
    }
}

const TEST_APP_ID = 'eafe45ab-d18f-4d19-988e-f7975f673b12';
const TEST_MODULE_ID = 'bbbc6aac-f8b4-45ca-8079-05ad401a20e1';
const TEST_SUBJECT = '8fb15552-b087-4f93-982b-77626c90651d';

function signedTestCertificate(string $key, ?string $module = null, array $overrides = []): string
{
    $settings = new ReflectionProperty(LicenseConfig::class, 'settings');
    $url = LicenseConfig::serverUrl();
    $original = $settings->getValue();

    if (! app()->bound('test.license.pair')) {
        app()->instance('test.license.pair', sodium_crypto_sign_keypair());
        test()->beforeApplicationDestroyed(static function () use ($settings, $original): void {
            $settings->setValue(null, $original);
        });
    }

    $pair = resolve('test.license.pair');
    $settings->setValue(null, [
        'server_url' => $url, 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'key_id' => 'test',
    ]);
    config(['app.id' => TEST_APP_ID, 'app.url' => 'https://example.com']);
    $encode = static fn (string $value): string => mb_rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $input = $encode('{"alg":"EdDSA","typ":"CLV","kid":"test"}') . '.' . $encode(json_encode([
        'product' => TEST_APP_ID, 'module' => $module, 'domain' => 'example.com', 'status' => 'active',
        'sub' => TEST_SUBJECT, 'key_hash' => hash('sha256', $key), 'activation_id' => 1,
        'iat' => now()->timestamp, 'exp' => now()->addDay()->timestamp, 'license_exp' => null, 'grace_until' => null,
        ...$overrides,
    ], JSON_THROW_ON_ERROR));

    return $input . '.' . $encode(sodium_crypto_sign_detached($input, sodium_crypto_sign_secretkey($pair)));
}

function signedAttributes(array $attributes): array
{
    $moduleId = null;

    if ($name = $attributes['module_name'] ?? null) {
        $moduleId = Module::config($name)['id'] ?? null;

        if (! Str::isUuid($moduleId)) {
            $moduleId = (string) Str::uuid();
            createFakeModule($name, [...Module::config($name), 'id' => $moduleId], Module::isEnabled($name));
        }
    }

    return [
        'license_uuid' => TEST_SUBJECT, 'activation_id' => 1, 'purchase_at' => now(),
        'signature' => signedTestCertificate($attributes['key'], $moduleId, [
            'license_exp' => ($attributes['expires_at'] ?? null)?->timestamp,
            'grace_until' => ($attributes['grace_until'] ?? null)?->timestamp,
        ]),
        ...$attributes,
    ];
}

function signedResponse(string $key, ?string $module = null, array $claims = []): array
{
    return ['status' => 'success', 'data' => [
        'id' => $key, 'uuid' => TEST_SUBJECT, 'activation_id' => 1, 'status' => 'valid',
        'offline_token' => ['token' => signedTestCertificate($key, $module, $claims)],
    ]];
}
