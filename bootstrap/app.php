<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CheckUserNotLocked;
use App\Http\Middleware\MaintenanceModeMiddleware;
use App\Providers\EventServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Tymon\JWTAuth\Http\Middleware\Authenticate;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            HandleCors::class,
        ]);

        $middleware->alias([
            'auth' => Authenticate::class,
            'admin' => AdminMiddleware::class,
            'not_locked' => CheckUserNotLocked::class,
            'maintenance' => MaintenanceModeMiddleware::class,
        ]);

        // General limit for every API route. The "api" prefix gives it a counter of its own,
        // so it does not share one with the limits declared on the routes.
        $middleware->throttleApi('60,1,api');
    })
    ->withProviders([
        EventServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
