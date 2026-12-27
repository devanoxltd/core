<?php

declare(strict_types=1);

namespace Devanox\Core\Helpers;

use Devanox\Core\Contracts\Models\Tenant;
use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class App
{
    /**
     * @return array{0: License, 1: object}
     *
     * @throws Exception
     */
    public static function verifyLicense(string $licenseKey, int|string|null $moduleId = null, ?string $localModuleName = null): array
    {
        throw_if(tenant() instanceof Tenant, Exception::class, __('core::module.central_only'));

        $appId = config('app.id');

        if (! is_string($appId) || ! Str::isUuid($appId) || ! is_string(parse_url(config()->string('app.url', ''), PHP_URL_HOST))) {
            throw new Exception(__('core::app.exception.error'));
        }

        if ($moduleId !== null) {
            if (! is_string($moduleId) || ! Str::isUuid($moduleId)) {
                throw new Exception(__('core::app.exception.error'));
            }

            $moduleId = mb_strtolower($moduleId);
            $localModuleName ??= Module::get()->first(static fn (object $item): bool => mb_strtolower((string) $item->id) === $moduleId)?->name;
            $installedId = is_string($localModuleName) && preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $localModuleName) ? Module::config($localModuleName)['id'] ?? null : null;

            if (! is_string($localModuleName) || ! preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $localModuleName)
                || ! is_string($installedId) || mb_strtolower($installedId) !== $moduleId || $moduleId === mb_strtolower($appId)) {
                throw new Exception(__('core::app.exception.error'));
            }
        } else {
            $localModuleName = null;
        }

        /** @var array{0: License, 1: object} $verified */
        $verified = Cache::lock('license.verify.' . ($localModuleName ?? 'core'), 60)->block(5, static function () use ($licenseKey, $moduleId, $localModuleName, $appId): array {
            $query = $localModuleName === null ? License::query()->isCore() : License::query()->isModule($localModuleName);
            $license = $query->first() ?? new License;
            $previousKey = $license->exists ? $license->key : null;
            $previousSeat = $license->activation_id;
            $response = Http::acceptJson()->withoutRedirecting()->timeout(10)
                ->post(LicenseConfig::serverUrl() . '/api/license/verify', [
                    'application_id' => mb_strtolower($appId),
                    'version' => config('app.version', '1.0.0'),
                    'license' => $licenseKey,
                    'domain' => self::resolveDomain(),
                    'module_id' => $moduleId,
                    'include_offline_token' => true,
                ]);

            if (! $response->successful() || $response->json('status') !== 'success' || self::isDenial($response)) {
                if ($previousKey === $licenseKey && self::isDenial($response)) {
                    $license->invalidate();
                }

                $message = $response->json('message');

                throw new Exception(is_string($message) ? $message : __('core::app.exception.error'));
            }

            $result = $response->object();
            $license->fill(['key' => $licenseKey, 'is_module' => $moduleId !== null, 'module_name' => $localModuleName]);

            if (! is_object($result) || ! is_object($result->data ?? null) || ! self::storeVerification($license, $result->data, false)) {
                throw new Exception(__('core::app.exception.error'));
            }

            if (is_string($previousKey) && $previousKey !== '' && $previousKey !== $licenseKey
                && ! License::query()->where('key', $previousKey)->exists()) {
                self::deactivateLicenseKey($previousKey, $moduleId, $previousSeat);
            }

            return [$license->refresh(), $result];
        });

        return $verified;
    }

    public static function isDenial(Response $response): bool
    {
        return (in_array($response->status(), [403, 404], true) && $response->json('status') === 'error')
            || ($response->successful() && in_array($response->json('data.status'), ['invalid', 'suspended', 'revoked', 'expired'], true));
    }

    public static function storeVerification(License $license, object $data, bool $refresh): bool
    {
        $certificate = $data->offline_token ?? null;

        if (! is_object($certificate) || ! is_string($data->uuid ?? null) || ! is_int($data->activation_id ?? null)
            || ! is_string($certificate->token ?? null)
            || ($refresh && ($license->license_uuid !== mb_strtolower($data->uuid) || $license->activation_id !== $data->activation_id))) {
            return false;
        }

        $module = $license->is_module ? Module::config((string) $license->module_name)['id'] ?? null : null;

        if ((property_exists($data, 'domain') && (! is_string($data->domain) || self::canonicalDomain($data->domain) !== self::canonicalDomain(self::resolveDomain())))
            || (property_exists($data, 'product') && (! is_object($data->product) || ! self::matchesIdentifier($data->product->id ?? null, config('app.id'))))
            || (property_exists($data, 'module_id') && ! self::matchesIdentifier($data->module_id, $module))
            || (isset($data->module) && (! is_object($data->module) || ! self::matchesIdentifier($data->module->id ?? null, $module)))) {
            return false;
        }

        $candidate = clone $license;
        $candidate->fill([
            'license_uuid' => mb_strtolower($data->uuid),
            'activation_id' => $data->activation_id,
            'purchase_code' => $data->purchase_code ?? null,
            'type' => $data->type ?? 'regular',
            'purchase_at' => $data->purchase_at ?? now(),
            'support_until' => $data->support_until ?? null,
            'expires_at' => $data->expires_at ?? null,
            'grace_until' => $data->grace_until ?? null,
            'signature' => $certificate->token,
            'status' => $data->status ?? null,
            'last_checked_at' => now(),
            'refresh_failures' => 0,
            'refresh_after' => null,
        ]);

        if (! $candidate->acceptsVerification($data)) {
            return false;
        }

        if ($license->exists) {
            return $license->commitResult($candidate->getDirty());
        }

        $license->fill($candidate->getAttributes())->saveOrFail();
        Cache::forget('license.valid.' . ($license->module_name ?? 'core'));

        return true;
    }

    /**
     * Release an active seat on the license server for the given key (best-effort).
     */
    public static function deactivateLicenseKey(string $licenseKey, int|string|null $moduleId = null, ?int $activationId = null): bool
    {
        if (tenant() instanceof Tenant) {
            return false;
        }

        try {
            $records = License::query()->where('key', $licenseKey)->get();
            $activationId ??= $records->first()?->activation_id;
            $response = Http::acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->post(LicenseConfig::serverUrl() . '/api/license/deactivate', [
                    'application_id' => config('app.id'),
                    'activation_id' => $activationId,
                    'module_id' => $moduleId,
                    'license' => $licenseKey,
                    'domain' => self::resolveDomain(),
                ]);

            if ((! $response->successful() || $response->json('status') !== 'success') && ! self::isDenial($response)) {
                return false;
            }

            foreach ($records as $record) {
                if ($record->activation_id === $activationId) {
                    $record->invalidate();
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Verify a compact Ed25519 offline license certificate locally using read-only
     * keys from LicenseConfig. The issuer may further restrict the accepted pins.
     *
     * @param  array<string, string>|null  $allowedKeys
     * @return array<string, mixed>|null
     */
    public static function verifyOfflineToken(
        string $token,
        ?string $expectedProduct = null,
        ?string $expectedModule = null,
        ?string $expectedDomain = null,
        ?array $allowedKeys = null,
    ): ?array {
        $active = LicenseConfig::publicKey();
        $id = LicenseConfig::keyId();
        $keys = [...LicenseConfig::previousKeys(), ...LicenseConfig::nextKeys()];

        if ($allowedKeys !== null) {
            if ($id === null || ($allowedKeys[$id] ?? null) !== $active) {
                $active = null;
            }

            $keys = array_values(array_filter($keys, static fn (array $entry): bool => ($allowedKeys[$entry['key_id']] ?? null) === $entry['public_key']));
        }

        return self::verifySignedTokenWithKeys(
            token: $token,
            activePublicKey: $active,
            activeKeyId: $id,
            previousKeys: $keys,
            expectedProduct: $expectedProduct,
            expectedModule: $expectedModule,
            expectedDomain: $expectedDomain,
        );
    }

    /** @return array<string, mixed>|null */
    public static function verifyIssuerToken(
        string $token,
        string $id,
        string $key,
        string $authorization,
        ?string $product,
        ?string $module,
        ?string $domain,
    ): ?array {
        if (! LicenseConfig::authorizesIssuer($id, $key, $authorization)) {
            return null;
        }

        return self::verifySignedTokenWithKeys($token, $key, $id, [], $product, $module, $domain);
    }

    private static function matchesIdentifier(mixed $value, mixed $expected): bool
    {
        return ($expected === null && $value === null)
            || (is_string($expected) && is_string($value) && mb_strtolower($value) === mb_strtolower($expected));
    }

    /**
     * @param  list<array{key_id: string, public_key: string}>  $previousKeys
     * @return array<string, mixed>|null
     */
    private static function verifySignedTokenWithKeys(
        string $token,
        ?string $activePublicKey,
        ?string $activeKeyId,
        array $previousKeys,
        ?string $expectedProduct = null,
        ?string $expectedModule = null,
        ?string $expectedDomain = null,
    ): ?array {
        $parts = explode('.', mb_trim($token));

        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $rawHeader = self::base64UrlDecode($encodedHeader);
        $rawPayload = self::base64UrlDecode($encodedPayload);
        $signature = self::base64UrlDecode($encodedSignature);

        if ($rawHeader === null || $rawPayload === null || $signature === null) {
            return null;
        }

        if ($signature === '' || mb_strlen($signature, '8bit') !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        $header = json_decode($rawHeader, true);

        if (! is_array($header) || ($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== 'CLV') {
            return null;
        }

        $kid = is_string($header['kid'] ?? null) && $header['kid'] !== '' ? $header['kid'] : null;

        if ($kid === null) {
            return null;
        }

        $candidates = self::candidatePublicKeys($activePublicKey, $activeKeyId, $previousKeys, $kid);
        $cacheKey = 'core.verified.' . hash('sha256', $token . ':' . implode(',', $candidates));
        $valid = ! app()->runningInConsole() && request()->attributes->get($cacheKey) === true;

        foreach ($valid ? [] : $candidates as $encodedPublicKey) {
            $publicKey = base64_decode($encodedPublicKey, true);

            if ($publicKey === false || $publicKey === '' || mb_strlen($publicKey, '8bit') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                continue;
            }

            if (sodium_crypto_sign_verify_detached($signature, $encodedHeader . '.' . $encodedPayload, $publicKey)) {
                $valid = true;

                if (! app()->runningInConsole()) {
                    request()->attributes->set($cacheKey, true);
                }

                break;
            }
        }

        if (! $valid) {
            return null;
        }

        $payload = json_decode($rawPayload, true);

        if (! is_array($payload)) {
            return null;
        }

        $now = now()->getTimestamp();

        if (! isset($payload['exp']) || ! is_int($payload['exp']) || $payload['exp'] <= $now) {
            return null;
        }

        $ttlDays = array_key_exists('ttl_days', $payload) ? $payload['ttl_days'] : 7;

        if (! is_int($ttlDays) || $ttlDays < 1 || $ttlDays > 365
            || ! is_int($payload['iat'] ?? null) || $payload['iat'] > $now + 300
            || $payload['exp'] <= $payload['iat'] || $ttlDays * 86400 < $payload['exp'] - $payload['iat']
            || ($payload['status'] ?? null) !== 'active'
            || ! is_int($payload['activation_id'] ?? null) || $payload['activation_id'] < 1
            || ! is_string($payload['key_hash'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $payload['key_hash'])
            || ! is_string($payload['domain'] ?? null) || $payload['domain'] === ''
            || ! array_key_exists('module', $payload)) {
            return null;
        }

        foreach (['sub', 'product', 'module'] as $claim) {
            if ($claim === 'module' && $payload[$claim] === null) {
                continue;
            }

            if (! is_string($payload[$claim] ?? null) || ! Str::isUuid($payload[$claim])) {
                return null;
            }

            $payload[$claim] = mb_strtolower($payload[$claim]);
        }

        foreach (['license_exp', 'grace_until'] as $field) {
            if (! array_key_exists($field, $payload) || ($payload[$field] !== null && ! is_int($payload[$field]))) {
                return null;
            }
        }

        $deadline = $payload['grace_until'] ?? $payload['license_exp'];

        if (($deadline !== null && $payload['exp'] > $deadline)
            || ($payload['grace_until'] !== null && ($payload['license_exp'] === null || $payload['grace_until'] < $payload['license_exp']))
            || ($expectedProduct !== null && $payload['product'] !== mb_strtolower($expectedProduct))
            || ($expectedModule !== null && $payload['module'] !== mb_strtolower($expectedModule))) {
            return null;
        }

        $payloadDomain = $payload['domain'];

        if ($expectedDomain !== null && self::canonicalDomain($payloadDomain) !== self::canonicalDomain($expectedDomain)) {
            return null;
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];

        foreach ($payload as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    private static function canonicalDomain(string $domain): string
    {
        $host = mb_strtolower(mb_trim(mb_rtrim($domain, '.'), '[]'));

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = (string) inet_ntop((string) inet_pton($host));
        }

        return $host;
    }

    private static function resolveDomain(): string
    {
        $appUrl = config('app.url');
        $parsedHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;

        return is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : request()->getHost();
    }

    /**
     * @param  list<array{key_id: string, public_key: string}>  $previousKeys
     * @return list<string>
     */
    private static function candidatePublicKeys(
        ?string $activePublicKey,
        ?string $activeKeyId,
        array $previousKeys,
        ?string $kid,
    ): array {
        $candidates = [];

        if ($activePublicKey !== null && $activePublicKey !== ''
            && ($kid === null || $activeKeyId === $kid)) {
            $candidates[] = $activePublicKey;
        }

        foreach ($previousKeys as $entry) {
            if ($entry['public_key'] !== '' && ($kid === null || $entry['key_id'] === $kid)) {
                $candidates[] = $entry['public_key'];
            }
        }

        return $candidates;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $remainder = mb_strlen($value, '8bit') % 4;

        if ($remainder === 1) {
            return null;
        }

        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded !== false && mb_rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === mb_rtrim($value, '=') ? $decoded : null;
    }
}
