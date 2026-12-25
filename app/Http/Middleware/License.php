<?php

declare(strict_types=1);

namespace Devanox\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\isLicenseValid;

final class License
{
    public const string ACTIVATION_ONLY = 'core.license.activation_only';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $module = null): Response
    {
        if (app()->runningUnitTests() || ! isAppInstalled() || isLicenseValid($module)) {
            return $next($request);
        }

        if ($module !== null) {
            return response()->json([
                'message' => __('core::module.commands.enable.invalid_license', ['module' => $module]),
            ], Response::HTTP_FORBIDDEN);
        }

        if ($request->isMethod('POST') && '/' . $request->path() === Livewire::getUpdateUri()) {
            $request->attributes->set(self::ACTIVATION_ONLY, true);

            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => __('core::install.not_activated'),
            ], Response::HTTP_FORBIDDEN);
        }

        if ($request->isMethod('GET') && $this->inAllowedRoutes($request)) {
            return $next($request);
        }

        return to_route('devanox.license.verify');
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
