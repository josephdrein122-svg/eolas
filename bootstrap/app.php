<?php

use App\Http\Middleware\AuthenticateIonadExtension;
use App\Http\Middleware\EnsureApprovedLoginLocation;
use App\Http\Middleware\EnsureBrandContext;
use App\Http\Middleware\EnsureCustomerPortal;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\EnsurePermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));

        $middleware->validateCsrfTokens(except: [
            'integrations/events/*',
        ]);

        $middleware->alias([
            'location' => EnsureApprovedLoginLocation::class,
            'mfa' => EnsureMfaVerified::class,
            'brand' => EnsureBrandContext::class,
            'permission' => EnsurePermission::class,
            'portal' => EnsureCustomerPortal::class,
            'ionad' => AuthenticateIonadExtension::class,
        ]);

        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            EnsureBrandContext::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
