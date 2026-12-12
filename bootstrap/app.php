<?php

use App\Http\Middleware\AddRuntimeHeader;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        // Cipi's health check and `cipi serverless cutover` request /up.
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Primary mode: API Gateway answers on an execute-api address of its
        // own. Only APP_URL's host (and its subdomains) and the hosts listed
        // in APP_TRUSTED_HOSTS may serve the app. Off in the local environment.
        $middleware->trustHosts(at: fn (): array => array_map(
            fn (string $host): string => '^'.preg_quote($host).'$',
            config('app.trusted_hosts', []),
        ));

        $middleware->append(AddRuntimeHeader::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
