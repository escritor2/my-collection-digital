<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Atrás do proxy HTTPS do Laravel Cloud: sem isso o Laravel
        // gera URLs http e o cookie de sessão segura não fecha.
        $middleware->trustProxies(at: '*');

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);

        $middleware->web(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'login',
            'logout',
            'register',
            'forgot-password',
            'reset-password/*',
            'api/*',
        ]);

        $middleware->encryptCookies(except: [
            'appearance',
            'sidebar_state',
            'XSRF-TOKEN',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
