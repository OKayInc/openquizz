<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $exception, Request $request): void {
            // Lobby forms have a known return page. A background request or another
            // open tab must not redirect a failed form to the session's previous URL.
            if (! $request->expectsJson() && $request->routeIs(
                'participants.teams.store', 'participants.teams.join',
                'participants.teams.leave', 'participants.teams.rotate', 'participants.check-in',
            )) {
                $exception->redirectTo(route('participants.lobby', $request->route('event')));
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
