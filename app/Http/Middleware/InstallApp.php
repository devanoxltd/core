<?php

declare(strict_types=1);

namespace Devanox\Core\Http\Middleware;

use Closure;
use Devanox\Core\Contracts\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

use function Devanox\Core\Helpers\isAppInstalled;
use function Devanox\Core\Helpers\tenancy;

final class InstallApp
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('install')) {
            abort_unless(! isAppInstalled() && License::isCentral($request), 404);
        }

        $installed = app()->runningUnitTests() || isAppInstalled();

        if (config('tenancy.enabled') === true) {
            $tenancy = tenancy();
            $host = $request->getHost();

            if (config('tenancy.current') !== null) {
                abort_unless($tenancy->tenant instanceof Tenant && $tenancy->getTenantByDomain($host)?->getKey() === $tenancy->tenant->getKey(), 404);
            } elseif (! $tenancy->tenant instanceof Tenant && ! $tenancy->isAppDomain($host)) {
                abort_unless($installed && $tenancy->isUnregisteredDomain($host), 404);

                URL::useOrigin($tenancy->centralUrl());

                try {
                    return $next($request);
                } finally {
                    URL::useOrigin(null);
                }
            }
        }

        if ($installed || $this->inAllowedRoutes($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(
                ['message' => __('core::install.not_installed')],
                Response::HTTP_FORBIDDEN,
            );
        }

        return to_route('devanox.install');
    }

    /**
     * Determine if the request is for an allowed install-time route.
     */
    private function inAllowedRoutes(Request $request): bool
    {
        $installRoutes = config('core.route_allow');

        if (! is_array($installRoutes) || $installRoutes === []) {
            $installRoutes = [
                'install',
                'livewire-*/*',
            ];
        }

        // Automatically allow the target install route path to prevent redirect loops.
        if (Route::has('devanox.install')) {
            $installPath = route('devanox.install', absolute: false);
            $installRoutes[] = mb_trim($installPath, '/') ?: '/';
        }

        return $request->is(...$installRoutes);
    }
}
