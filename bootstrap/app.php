<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'student' => \App\Http\Middleware\EnsureStudent::class,
            'portal.fee' => \App\Http\Middleware\EnsurePortalFeePaid::class,
            'staff' => \App\Http\Middleware\EnsureStaff::class,
            'module' => \App\Http\Middleware\EnsureModule::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API always answers in JSON, even for browser-style requests.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        // A request bigger than post_max_size arrives empty; say so instead of a bare 413.
        $exceptions->render(fn (\Illuminate\Http\Exceptions\PostTooLargeException $e) => response()->json([
            'message' => \App\Support\Uploads::postTooLargeMessage(),
        ], 413));
    })->create();
