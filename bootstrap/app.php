<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // MCP clients are not browsers: never redirect them to a login page
        // (there is none, and route('login') would throw). Other routes keep
        // the framework default.
        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('mcp/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // MCP routes always get JSON errors (401, 429, ...), even when the
        // client sends no Accept header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('mcp/*') || $request->expectsJson(),
        );
    })->create();
