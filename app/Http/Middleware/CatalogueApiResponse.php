<?php

namespace App\Http\Middleware;

use App\Models\CatalogueApiActivity;
use App\Models\CatalogueApiToken;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class CatalogueApiResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('catalogue_api_request_id', (string) Str::uuid7());
        $started = hrtime(true);
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            // Laravel's routing pipeline normally renders exceptions before they reach this layer.
            $response = app(ExceptionHandler::class)->render($request, $exception);
            app(ExceptionHandler::class)->report($exception);
        }
        $response = self::normalizeResponse($request, $response);
        $token = $request->attributes->get('catalogue_api_token');
        if (! $token instanceof CatalogueApiToken) {
            // Invalid or IP-throttled traffic must not bypass the limiter by creating unbounded database history.
            return $response;
        }

        try {
            $activity = new CatalogueApiActivity;
            $activity->request_id = $request->attributes->get('catalogue_api_request_id');
            $activity->token_id = $token->id;
            $activity->user_id = $token->user_id;
            // Store the registered pattern, never the actual URL, identifiers, query, payload or headers.
            $activity->route_pattern = $request->route()?->uri() ?? 'unmatched';
            $activity->method = in_array($request->method(), ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)
                ? $request->method() : 'OTHER';
            $activity->status = $response->getStatusCode();
            $activity->duration_ms = min(4294967295, (int) round((hrtime(true) - $started) / 1000000));
            $activity->created_at = now();
            $activity->save();
        } catch (Throwable $exception) {
            // A history-write failure must not turn a committed mutation into a misleading failed response.
            Log::warning('Catalogue API activity could not be recorded.', [
                'request_id' => $request->attributes->get('catalogue_api_request_id'),
                'exception_type' => get_class($exception),
            ]);
        }

        return $response;
    }

    public static function normalizeResponse(Request $request, Response $response): Response
    {
        $requestId = $request->attributes->get('catalogue_api_request_id');
        if (! is_string($requestId) || ! Str::isUuid($requestId, 7)) {
            $requestId = (string) Str::uuid7();
            $request->attributes->set('catalogue_api_request_id', $requestId);
        }

        $status = $response->getStatusCode();
        if ($status >= 400) {
            $body = json_decode($response->getContent() ?: '{}', true);
            $body = is_array($body) ? $body : [];
            $message = match ($status) {
                401 => 'A valid bearer credential is required.',
                403 => 'This request is not permitted for your account and credential.',
                404 => 'The requested resource was not found.',
                405 => 'This HTTP method is not supported.',
                409 => 'The request conflicts with the current state.',
                413 => 'The request is too large.',
                422 => 'The submitted data is invalid.',
                429 => 'Too many API requests.',
                default => $status >= 500 ? 'The API could not complete this request.' : 'The API request could not be accepted.',
            };
            if (in_array($status, [409, 422], true) && isset($body['message']) && is_string($body['message'])) {
                $message = mb_substr($body['message'], 0, 1000);
            }
            $payload = ['message' => $message, 'request_id' => $requestId];
            if ($status === 422 && isset($body['errors']) && is_array($body['errors'])) {
                $payload['errors'] = $body['errors'];
            }
            $headers = [];
            foreach (['WWW-Authenticate', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Allow'] as $name) {
                if ($response->headers->has($name)) {
                    $headers[$name] = $response->headers->get($name);
                }
            }
            $response = response()->json($payload, $status, $headers);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
