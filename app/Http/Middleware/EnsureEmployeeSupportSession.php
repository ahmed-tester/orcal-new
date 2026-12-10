<?php

namespace App\Http\Middleware;

use App\Services\Employees\EmployeeSupportSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmployeeSupportSession
{
    public function __construct(private EmployeeSupportSession $support) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->support->active()) {
            return $next($request);
        }

        if ($request->routeIs('filament.admin.auth.logout') || ! $this->support->hasEmployeeIdentity()) {
            return $this->support->signOut();
        }

        $administrator = $this->support->administrator();

        if ($administrator === null) {
            return $this->support->signOut();
        }

        if ($this->support->expired() || ! $this->support->employeeCanContinue()) {
            return $this->support->resume($administrator);
        }

        $response = $next($request);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
