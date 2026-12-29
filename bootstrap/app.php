<?php

use App\Http\Middleware\EnforceProjectRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        channels: __DIR__.'/../routes/channels.php',
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => response()->json(['message' => 'Unauthenticated.'], 401));
        $middleware->alias(['project.role' => EnforceProjectRole::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A malformed id in request data (a filter, a validation `exists` rule) reaches
        // Postgres as invalid uuid text (SQLSTATE 22P02). That is bad input, not a server error.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (($e->errorInfo[0] ?? $e->getCode()) === '22P02') {
                return response()->json(['message' => 'The request contains an invalid identifier.'], 422);
            }

            return null;
        });
    })->create();
