<?php

declare(strict_types=1);

namespace Devanox\Core\Helpers;

use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
        $verifyUrl = LicenseConfig::serverUrl() . '/api/license/verify';
        $domain = self::resolveDomain();

        $response = Http::acceptJson()
            ->withoutRedirecting()
            ->timeout(10)
            ->retry(3, 100, throw: false)
            ->post($verifyUrl, [
                'application_id' => config('app.id'),
                'version' => config('app.version', '1.0.0'),
                'license' => $licenseKey,
                'domain' => $domain,
                'module_id' => $moduleId,
                'include_offline_token' => true,
            ]);

        if (! $response->successful()) {
            if (in_array($response->status(), [403, 404], true) && $response->json('status') === 'error') {
                $current = License::query()->where('key', $licenseKey);

                if ($moduleId === null) {
                    $current->isCore()->update(['status' => 'invalid']);
                } elseif ($localModuleName !== null && (Module::config($localModuleName)['id'] ?? null) === $moduleId) {
                    $current->isModule($localModuleName)->update(['status' => 'invalid']);
                }
            }

            $message = $response->json('message');
            $message = is_string($message) ? $message : __('core::app.exception.error');

            throw new Exception($message);
        }

        /** @var object{status: string, data: object{id?: string, purchase_code?: string|null, type?: string, purchase_at?: string|null, support_until?: string|null, expires_at?: string|null, grace_until?: string|null, status?: string, module?: object{name?: string}|null, offline_token?: object{token?: string}|null}, message?: string}|null $responseData */
        $responseData = $response->object();

        if ($responseData === null || ! isset($responseData->status) || $responseData->status !== 'success' || ! is_object($responseData->data ?? null)) {
            $message = $responseData->message ?? __('core::app.exception.error');

            throw new Exception(is_string($message) ? $message : __('core::app.exception.error'));
        }

        $data = $responseData->data;
        $module = property_exists($data, 'module') ? $data->module : null;
        $serverModuleName = is_object($module) && property_exists($module, 'name')
            ? $module->name
            : null;
        $isModule = $moduleId !== null;
        $moduleName = is_string($localModuleName) && mb_trim($localModuleName) !== ''
            ? mb_trim($localModuleName)
            : $serverModuleName;

        if ($isModule && (! is_string($moduleName) || mb_trim($moduleName) === '')) {
            throw new Exception(__('core::app.exception.error'));
        }

        $offlineToken = property_exists($data, 'offline_token')
            && is_object($data->offline_token)
            && is_string($data->offline_token->token ?? null)
            && $data->offline_token->token !== ''
            ? $data->offline_token->token
            : null;

        $newKey = is_string($data->id ?? null) && $data->id !== '' ? $data->id : $licenseKey;

        /** @var License|null $license */
        $license = License::query()
            ->when($isModule, fn (Builder $query): Builder => $query->isModule((string) $moduleName))
            ->unless($isModule, fn (Builder $query): Builder => $query->isCore())
            ->first();

        if (! $license instanceof License) {
            /** @var License $license */
            $license = License::query()
                ->where('key', $newKey)
                ->when(
                    $isModule,
                    fn (Builder $query): Builder => $query
                        ->where('is_module', true)
                        ->where(function (Builder $inner) use ($moduleName, $serverModuleName): void {
                            $inner->where('module_name', (string) $moduleName);

                            if (is_string($serverModuleName) && $serverModuleName !== '' && $serverModuleName !== $moduleName) {
                                $inner->orWhere('module_name', $serverModuleName);
                            }
                        }),
                )
                ->unless($isModule, fn (Builder $query): Builder => $query->isCore())
                ->firstOrNew();
        }

        $previousKey = $license->exists && $license->key !== '' && $license->key !== $newKey
            ? $license->key
            : null;
        $previousModuleName = $license->module_name;

        $license->fill([
            'key' => $newKey,
            'purchase_code' => $data->purchase_code ?? null,
            'type' => $data->type ?? 'regular',
            'purchase_at' => $data->purchase_at ?? now(),
            'support_until' => property_exists($data, 'support_until') ? $data->support_until : null,
            'expires_at' => property_exists($data, 'expires_at') ? $data->expires_at : null,
            'grace_until' => property_exists($data, 'grace_until') ? $data->grace_until : null,
            'signature' => $offlineToken,
            'is_module' => $isModule,
            'module_name' => $moduleName,
            'status' => $data->status ?? 'valid',
            'last_checked_at' => now(),
        ]);

        if (! $license->acceptsVerification($data)) {
            throw new Exception(__('core::app.exception.error'));
        }

        $license->save();

        if ($previousKey !== null && ! License::query()->where('key', $previousKey)->exists()) {
            self::deactivateLicenseKey($previousKey, $moduleId);
        }

        if ($previousModuleName !== null && $previousModuleName !== $moduleName) {
            Cache::forget('license.valid.' . $previousModuleName);
        }

        Cache::forget($moduleName !== null ? 'license.valid.' . $moduleName : 'license.valid.core');

        return [$license, $responseData];
    }

    /**
     * Release an active seat on the license server for the given key (best-effort).
     */
    public static function deactivateLicenseKey(string $licenseKey, int|string|null $moduleId = null): bool
    {
        try {
            $response = Http::acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->post(LicenseConfig::serverUrl() . '/api/license/deactivate', [
                    'application_id' => config('app.id'),
                    'module_id' => $moduleId,
                    'license' => $licenseKey,
                    'domain' => self::resolveDomain(),
                ]);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Verify a compact Ed25519 offline license certificate locally using read-only
     * keys from LicenseConfig. Supports rollover via LicenseConfig::PREVIOUS_KEYS
     * matched by header kid.
     *
     * @return array<string, mixed>|null
     */
    public static function verifyOfflineToken(
        string $token,
        ?string $expectedProduct = null,
        ?string $expectedModule = null,
        ?string $expectedDomain = null,
    ): ?array {
        return self::verifySignedTokenWithKeys(
            token: $token,
            activePublicKey: LicenseConfig::publicKey(),
            activeKeyId: LicenseConfig::keyId(),
            previousKeys: LicenseConfig::previousKeys(),
            expectedProduct: $expectedProduct,
            expectedModule: $expectedModule,
            expectedDomain: $expectedDomain,
        );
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
        $candidates = self::candidatePublicKeys($activePublicKey, $activeKeyId, $previousKeys, $kid);
        $valid = false;

        foreach ($candidates as $encodedPublicKey) {
            $publicKey = base64_decode($encodedPublicKey, true);

            if ($publicKey === false || $publicKey === '' || mb_strlen($publicKey, '8bit') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                continue;
            }

            if (sodium_crypto_sign_verify_detached($signature, $encodedHeader . '.' . $encodedPayload, $publicKey)) {
                $valid = true;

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

        if (isset($payload['iat']) && is_int($payload['iat']) && $payload['iat'] > $now + 300) {
            return null;
        }

        if (($payload['status'] ?? null) !== 'active') {
            return null;
        }

        $payloadProduct = $payload['product'] ?? null;

        if ($expectedProduct !== null && ((! is_string($payloadProduct) && ! is_int($payloadProduct)) || (string) $payloadProduct !== $expectedProduct)) {
            return null;
        }

        $payloadModule = $payload['module'] ?? null;

        if ($expectedModule !== null && ((! is_string($payloadModule) && ! is_int($payloadModule)) || (string) $payloadModule !== $expectedModule)) {
            return null;
        }

        $payloadDomain = $payload['domain'] ?? null;

        if ($expectedDomain !== null && (! is_string($payloadDomain) || self::canonicalDomain($payloadDomain) !== self::canonicalDomain($expectedDomain))) {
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
            && ($kid === null || $activeKeyId === null || $activeKeyId === '' || $activeKeyId === $kid)) {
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

        return $decoded === false ? null : $decoded;
    }
}
