<?php

declare(strict_types=1);

namespace Devanox\Core\Http\Middleware;

use Closure;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\isLicenseValid;
use function Devanox\Core\Helpers\tenancy;
use function Devanox\Core\Helpers\tenant;

final class License
{
    public const string ACTIVATION_ONLY = 'core.license.activation_only';

    public static function canRecoverIssuer(Request $request): bool
    {
        return Route::has('api.license.health') && self::isCentral($request)
            && $request->getHost() === config('app.domain')
            && $request->getHost() === parse_url(LicenseConfig::serverUrl(), PHP_URL_HOST);
    }

    public static function isCentral(Request $request): bool
    {
        return ! config('tenancy.enabled') || (! tenant() instanceof \Devanox\Core\Contracts\Models\Tenant && tenancy()->isAppDomain($request->getHost()));
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $module = null): Response
    {
        if ($module !== null) {
            abort_unless(Module::isAvailable($module), 404);
        }

        if (app()->runningUnitTests() || ! isAppInstalled()) {
            return $next($request);
        }

        $central = self::isCentral($request);

        abort_if(! $central && ($module === 'License' || $request->is('license/verify')
            || (Route::has('api.license.health') && $request->is('license', 'license/*', 'api/license/*', 'settings/license-management'))), 404);

        if ($request->isMethod('GET') && ($module === null || $module === 'License')
            && $request->is('api/license/health', 'api/license/public-key', 'license/settings') && self::canRecoverIssuer($request)) {
            return $next($request);
        }

        if ($module === null && $this->isRecoveryLogin($request) && self::canRecoverIssuer($request)) {
            return $next($request);
        }

        if ($module === null ? isLicenseValid() : Module::hasRuntimeLicense($module)) {
            return $next($request);
        }

        $json = $request->expectsJson() || $request->is('api/*') || $request->hasHeader('X-Livewire');

        if ($module !== null) {
            $message = __('core::module.commands.enable.invalid_license', ['module' => $module]);

            return $json ? response()->json(['message' => $message], Response::HTTP_FORBIDDEN)
                : response(e($message), Response::HTTP_FORBIDDEN);
        }

        $updatePath = parse_url(Livewire::getUpdateUri(), PHP_URL_PATH);

        if ($central && $request->isMethod('POST') && in_array($updatePath, [$request->getPathInfo(), $request->getBaseUrl() . $request->getPathInfo()], true)) {
            $request->attributes->set(self::ACTIVATION_ONLY, true);

            return $next($request);
        }

        if ($json) {
            return response()->json(['message' => __('core::install.not_activated')], Response::HTTP_FORBIDDEN);
        }

        if ($request->isMethod('GET') && $this->inAllowedRoutes($request)) {
            return $next($request);
        }

        abort_unless($central, 403);

        return to_route('devanox.license.verify');
    }

    private function isRecoveryLogin(Request $request): bool
    {
        $routes = match ($request->method()) {
            'GET' => ['login', 'two-factor.login', 'passkey.login-options'],
            'POST' => ['login.store', 'two-factor.login.store', 'passkey.login', 'logout'],
            default => [],
        };

        return array_any($routes, fn (string $name): bool => Route::has($name) && $request->getPathInfo() === route($name, absolute: false));
    }

    /**
     * Determine if the request is for an allowed license verification route.
     */
    private function inAllowedRoutes(Request $request): bool
    {
        $allowedRoutes = [
            mb_ltrim(EndpointResolver::scriptPath(), '/'),
            mb_ltrim(EndpointResolver::scriptPath(true), '/'),
        ];

        // Automatically allow the target license route path to prevent redirect loops.
        if (Route::has('devanox.license.verify')) {
            $licensePath = route('devanox.license.verify', absolute: false);
            $allowedRoutes[] = mb_trim($licensePath, '/') ?: '/';
        }

        return $request->is(...$allowedRoutes);
    }
}
