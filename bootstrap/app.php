<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Keep a single withMiddleware() call: a second one replaces the first one's groups.
        // EnsureFrontendRequestsAreStateful must stay out: the dashboard uses bearer tokens,
        // and stateful mode would demand a CSRF token on every POST from pocket.sd.
        $middleware->api(prepend: [
            \App\Http\Middleware\LimitPageSize::class,
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        // There is no login page here, so signed-out requests get a 401 instead of a redirect.
        $middleware->redirectGuestsTo(fn () => null);

        // Register middleware aliases
        $middleware->alias([
            'log.activity' => \App\Http\Middleware\LogActivity::class,
            'dashboard.permission' => \App\Http\Middleware\EnsureDashboardPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
    })->create();
