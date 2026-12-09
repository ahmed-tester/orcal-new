<?php

namespace App\Http\Middleware;

use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Services\Performance\PerformanceDashboardDiagnostics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MeasurePerformanceDashboard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('performance.diagnostics_enabled', false) || ! $this->isCandidate($request)) {
            return $next($request);
        }

        $started = hrtime(true);
        $timing = new PerformanceDashboardDiagnostics;
        $previous = $request->attributes->get(PerformanceDashboardDiagnostics::REQUEST_ATTRIBUTE);
        $request->attributes->set(PerformanceDashboardDiagnostics::REQUEST_ATTRIBUTE, $timing);

        try {
            $response = $next($request);
            $user = $request->user();
            if ($timing->isDashboard() && $response->isSuccessful()
                && $user?->status === 'active' && $user->isSuperAdmin()) {
                $pipeline = (hrtime(true) - $started) / 1e6;
                $php = defined('LARAVEL_START') && in_array(PHP_SAPI, ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'cli-server'], true)
                    ? (microtime(true) - LARAVEL_START) * 1000 : null;
                $existing = $response->headers->get('Server-Timing');
                $response->headers->set('Server-Timing', ($existing ? $existing.', ' : '').$timing->header($pipeline, $php));
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        } finally {
            if ($previous === null) {
                $request->attributes->remove(PerformanceDashboardDiagnostics::REQUEST_ATTRIBUTE);
            } else {
                $request->attributes->set(PerformanceDashboardDiagnostics::REQUEST_ATTRIBUTE, $previous);
            }
        }
    }

    private function isCandidate(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            return $request->is('company-department-performance', '*/company-department-performance');
        }
        if (! $request->isMethod('POST') || ! $request->hasHeader('X-Livewire')) {
            return false;
        }

        $components = $request->input('components');
        if (! is_array($components) || $components === []) {
            return false;
        }
        foreach ($components as $component) {
            if (! is_array($component)) {
                return false;
            }
            $snapshot = $component['snapshot'] ?? null;
            $name = is_string($snapshot) ? (json_decode($snapshot, true)['memo']['name'] ?? null) : null;
            if (! is_string($name) || ($name !== CompanyDepartmentPerformance::class
                && $name !== 'company-department-performance' && ! str_ends_with($name, '.company-department-performance'))) {
                return false;
            }
        }

        // This is only a hint; the verified component lifecycle must mark the page.
        return true;
    }
}
