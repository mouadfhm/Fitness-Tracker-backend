<?php

use App\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\CorsMiddleware;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\RememberLocale;
use App\Http\Middleware\CompressResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Only proxies on private networks (nginx and anything in front of it on
        // the Docker network) may say who the client is. With '*', a client
        // reaching PHP directly could set X-Forwarded-For and choose the IP
        // address that the login and reset limits count.
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
            '::1',
            'fc00::/7',
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'remember.locale' => RememberLocale::class,
        ]);

        $middleware->prepend(CorsMiddleware::class);
        $middleware->append(SetLocale::class);
        $middleware->append(CompressResponse::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
