<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTestRouteAccess
{
    public static function enabled(): bool
    {
        return ! app()->isProduction() || config('app.enable_test_routes', false) === true;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->isProduction()) {
            return $next($request);
        }

        // Recheck the switch even when routes are cached.
        abort_unless(self::enabled(), 404);

        $user = $request->user();
        abort_unless($user, 401);
        abort_unless($user->status === 'active' && $user->isSuperAdmin(), 403);

        $response = $next($request);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
