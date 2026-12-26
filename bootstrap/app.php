<?php

use App\Http\Middleware\AddNoIndexHeader;
use App\Http\Middleware\EnsureEmployeeSupportSession;
use App\Http\Middleware\EnsureTestRouteAccess;
use App\Http\Middleware\MeasurePerformanceDashboard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            if (EnsureTestRouteAccess::enabled()) {
                Route::middleware(['web', EnsureTestRouteAccess::class])->group(base_path('routes/test.php'));
            }
            Route::middleware('web')->group(base_path('routes/mail.php'));
        },
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AddNoIndexHeader::class);
        $middleware->append(MeasurePerformanceDashboard::class);
        $middleware->web(append: [EnsureEmployeeSupportSession::class]);

        // Validate the request before support can change its authenticated identity.
        $middleware->appendToPriorityList(StartSession::class, VerifyCsrfToken::class);
        $middleware->appendToPriorityList(VerifyCsrfToken::class, EnsureEmployeeSupportSession::class);

        $middleware->validateCsrfTokens(except: [
            'iclock/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
