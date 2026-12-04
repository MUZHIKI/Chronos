<?php

use App\Access\Scope;
use App\Data\ApiError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/sessions', 'storage/framework/cache', 'storage/framework/views'] as $directory) {
    $path = __DIR__.'/../'.$directory;
    if (!is_dir($path)) {
        @mkdir($path, 0775, true);
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias(['team' => Scope::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));
        $exceptions->respond(fn ($response) => ApiError::format($response, request()));
    })
    ->create();
