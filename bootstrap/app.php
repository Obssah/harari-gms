<?php

use App\Support\Site;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (Application $app): void {
            // One codebase, two sites (ADR-0020). Each deployment registers
            // only its own routes. A web request without a valid GMS_SITE
            // fails closed; console commands outside a deployment may run
            // without one. Tests boot like a web request.
            $site = $app->runningInConsole() && ! $app->runningUnitTests()
                ? Site::currentOrNull()
                : Site::current();

            if ($site?->routeFile() !== null) {
                Route::middleware('web')->group($site->routeFile());
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
