<?php

declare(strict_types=1);

namespace Devanox\Core\Support;

/**
 * Immutable licensing configuration bundled inside the core package.
 *
 * Values are loaded exclusively from the package-internal license-settings.php
 * file — never from Laravel config() or env() — so client applications cannot
 * redirect license verification or swap Ed25519 trust keys at runtime.
 */
final class LicenseConfig
{
    private const string LICENSE_SIGNER_CLASS = 'Modules\\License\\App\\Services\\OfflineTokenSigner';

    /** @var array<array-key, mixed>|null */
    private static ?array $settings = null;

    public static function isIssuerFor(?string $module): bool
    {
        return ($module === null || $module === 'License') && self::isGenuineLicenseServer();
    }

    public static function serverUrl(): string
    {
        $url = self::settings()['server_url'] ?? '';

        return is_string($url) ? mb_rtrim(mb_trim($url), '/') : '';
    }

    public static function offlineGraceDays(): int
    {
        $days = self::settings()['offline_grace_days'] ?? 1;

        return is_int($days) && $days >= 0 ? $days : 1;
    }

    public static function publicKey(): ?string
    {
        $key = self::settings()['public_key'] ?? null;

        return is_string($key) && mb_trim($key) !== '' ? mb_trim($key) : null;
    }

    public static function keyId(): ?string
    {
        $keyId = self::settings()['key_id'] ?? null;

        return is_string($keyId) && mb_trim($keyId) !== '' ? mb_trim($keyId) : null;
    }

    /** @return list<array{key_id: string, public_key: string}> */
    public static function previousKeys(): array
    {
        return self::normalizePreviousKeys(self::settings()['previous_keys'] ?? []);
    }

    private static function isGenuineLicenseServer(string $signerClass = self::LICENSE_SIGNER_CLASS, ?string $expectedPublicKey = null): bool
    {
        if (! class_exists($signerClass) && ! app()->bound($signerClass)) {
            return false;
        }

        $signer = resolve($signerClass);

        if (! is_object($signer) || ! is_callable([$signer, 'signIssuerChallenge'])) {
            return false;
        }

        $publicKey = base64_decode($expectedPublicKey ?? self::publicKey() ?? '', true);

        if ($publicKey === false || $publicKey === '' || mb_strlen($publicKey, '8bit') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        $challenge = random_bytes(32);
        $signature = $signer->signIssuerChallenge($challenge);

        return is_string($signature)
            && $signature !== ''
            && mb_strlen($signature, '8bit') === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, 'core-issuer:' . $challenge, $publicKey);
    }

    /** @return list<array{key_id: string, public_key: string}> */
    private static function normalizePreviousKeys(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $keyId = $entry['key_id'] ?? null;
            $publicKey = $entry['public_key'] ?? null;

            if (! is_string($keyId) || $keyId === '' || ! is_string($publicKey) || $publicKey === '') {
                continue;
            }

            $normalized[] = [
                'key_id' => $keyId,
                'public_key' => $publicKey,
            ];
        }

        return $normalized;
    }

    /** @return array<array-key, mixed> */
    private static function settings(): array
    {
        if (self::$settings === null) {
            $loaded = require __DIR__ . '/license-settings.php';
            self::$settings = is_array($loaded) ? $loaded : [];
        }

        return self::$settings;
    }
}
