<?php

use App\Http\Middleware\EnforceAcademyModules;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\ProtectStagedStaffRoutes;
use App\Http\Middleware\ResolveActiveRole;
use App\Http\Middleware\ResolveOrganizationContext;
use App\Http\Middleware\ResolvePlatformContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            EnsureAccountIsActive::class,
            EnsurePasswordIsChanged::class,
            ResolvePlatformContext::class,
            ResolveOrganizationContext::class,
            ResolveActiveRole::class,
            ProtectStagedStaffRoutes::class,
            EnforceAcademyModules::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
