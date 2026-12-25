<?php

declare(strict_types=1);

namespace Devanox\Core\Http\Middleware;

use Closure;
use Devanox\Core\Support\LicenseConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\isLicenseValid;

final class License
{
    private const string LICENSE_SIGNER_CLASS = 'Modules\\License\\App\\Services\\OfflineTokenSigner';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->runningUnitTests() || ! isAppInstalled() || isLicenseValid() || $this->isGenuineLicenseServer()) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => __('core::install.not_activated'),
            ], Response::HTTP_FORBIDDEN);
        }

        if ($this->inAllowedRoutes($request)) {
            return $next($request);
        }

        return to_route('devanox.license.verify');
    }

    /**
     * Determine whether this installation is the genuine central license server.
     *
     * Requires both the License server module signer class and the Ed25519 private key
     * matching the immutable public key bundled in LicenseConfig.
     */
    private function isGenuineLicenseServer(string $signerClass = self::LICENSE_SIGNER_CLASS, ?string $expectedPublicKey = null): bool
    {
        if (! class_exists($signerClass) || ! method_exists($signerClass, 'configuredPrivateKey')) {
            return false;
        }

        $signer = resolve($signerClass);

        if (! is_object($signer)) {
            return false;
        }

        /** @var callable(): mixed $getter */
        $getter = [$signer, 'configuredPrivateKey'];
        $privateKey = $getter();

        return $this->matchesServerPublicKey(
            $expectedPublicKey ?? LicenseConfig::publicKey(),
            is_string($privateKey) && mb_trim($privateKey) !== '' ? mb_trim($privateKey) : null,
        );
    }

    /**
     * Cryptographically verify that the local signing private key matches the trusted public key.
     */
    private function matchesServerPublicKey(?string $expectedPublicKey, ?string $privateKey): bool
    {
        if ($expectedPublicKey === null || $expectedPublicKey === '' || $privateKey === null) {
            return false;
        }

        $expectedRaw = base64_decode($expectedPublicKey, true);

        if ($expectedRaw === false || $expectedRaw === '' || mb_strlen($expectedRaw, '8bit') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        $secretRaw = base64_decode($privateKey, true);

        if ($secretRaw === false || $secretRaw === '' || mb_strlen($secretRaw, '8bit') !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return false;
        }

        return hash_equals($expectedRaw, sodium_crypto_sign_publickey_from_secretkey($secretRaw));
    }

    /**
     * Determine if the request is for an allowed license verification route.
     */
    private function inAllowedRoutes(Request $request): bool
    {
        $allowedRoutes = [
            'livewire-*/*',
        ];

        // Automatically allow the target license route path to prevent redirect loops.
        if (Route::has('devanox.license.verify')) {
            $licensePath = route('devanox.license.verify', absolute: false);
            $allowedRoutes[] = mb_trim($licensePath, '/') ?: '/';
        }

        return $request->is(...$allowedRoutes);
    }
}
