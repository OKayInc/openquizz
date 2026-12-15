<?php

use App\Http\Middleware\AuthenticateCatalogueApi;
use App\Http\Middleware\CatalogueApiResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [CatalogueApiResponse::class, AuthenticateCatalogueApi::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $error): ?bool {
            if (request()->is('api/*')) {
                // Framework exception traces can include submitted answers or credentials.
                Log::error('Catalogue API request failed.', [
                    'request_id' => request()->attributes->get('catalogue_api_request_id'),
                    'exception_type' => $error::class,
                ]);

                return false;
            }

            return null;
        });
        $exceptions->respond(function (Response $response): Response {
            return request()->is('api/*') ? CatalogueApiResponse::normalizeResponse(request(), $response) : $response;
        });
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
