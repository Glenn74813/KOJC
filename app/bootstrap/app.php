<?php

use App\Http\Middleware\CloudflareGateway;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(CloudflareGateway::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [
            EnsureUserIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Public forms: say "try again in a minute" on the form instead of showing an error page.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            $field = ['public.register.store' => 'leader.phone', 'public.resend.store' => 'contact'][$request->route()?->getName()] ?? null;
            if ($field) {
                return back()->withErrors([$field => 'Too many attempts. Please wait a minute and try again.']);
            }
        });
        // Reports to Sentry when SENTRY_LARAVEL_DSN is set; no-op otherwise.
        Integration::handles($exceptions);
    })->create();
