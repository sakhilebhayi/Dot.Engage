<?php

use App\Http\Middleware\EnsureCompanyHoldsPlatform;
use App\Http\Middleware\EnsurePlatformOperator;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\SecurityHeaders;
use App\Services\Guardian\ErrorCounter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'operator' => EnsurePlatformOperator::class,
            'entitled' => EnsureCompanyHoldsPlatform::class,
            // R-81: a signed-in person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED).
            // Always placed one ahead of `entitled`, in the same two uses (`follows`, `follows:workspace`), and never
            // in the web group: invitation, verification and sign-in pages are in that group.
            'follows' => FollowBusinessContext::class,
        ]);

        // Last in the global stack so it sees every response, including 404s and error pages.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Feeds the guardian's hourly error counter (ErrorRateCheck). The
        // counter swallows its own failures, so this cannot break reporting.
        $exceptions->report(function (Throwable $e): void {
            app(ErrorCounter::class)->record($e);
        });
    })->create();
