<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use ZionEX\Platform\Licensing\LicenseException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The back office is a separate app that talks JSON: no sign-in page to send people to.
        $middleware->redirectGuestsTo(fn () => null);
        // Behind a proxy that does https (Docker with Caddy, a hosting load balancer): trust what it says about the address
        // and https, only when TRUSTED_PROXIES names it (an address, a list, or * when nothing else can reach Zoe).
        if (($proxies = env('TRUSTED_PROXIES')) !== null && $proxies !== '') {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'auth/*', 'my-api/*') || $request->expectsJson(),
        );
        // A rule the person broke (structure, staff, roles) or a licence limit: a plain message, not a server error.
        $exceptions->render(fn (DomainException $e, Request $request) => $request->is('api/*', 'auth/*', 'my-api/*')
            ? response()->json(['message' => $e->getMessage()], 422) : null);
        $exceptions->render(fn (LicenseException $e, Request $request) => $request->is('api/*', 'auth/*')
            ? response()->json(['message' => $e->getMessage(), 'licence' => $e->reason], 423) : null);
    })->create();
