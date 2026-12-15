<?php

namespace App\Http\Middleware;

use App\Domain\Identity\CatalogueOAuth;
use App\Models\CatalogueApiActivity;
use App\Models\CatalogueApiToken;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class CatalogueMcpResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('catalogue_api_request_id', (string) Str::uuid7());
        $request->attributes->set('catalogue_oauth_resource', CatalogueOAuth::resource());
        $started = hrtime(true);
        try {
            $origin = $request->header('Origin');
            $parts = parse_url(CatalogueOAuth::issuer());
            $ownOrigin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            abort_if($origin !== null && ! in_array($origin, [$ownOrigin, ...config('catalogue-mcp.allowed_origins', [])], true), 403);
            abort_if(strlen($request->getContent()) > (int) config('catalogue-mcp.max_request_bytes', 524288), 413);
            // Tokens and inputs belong in headers and the JSON message, never in URL parameters.
            abort_if($request->query() !== [], 400);
            if ($request->isMethod('POST')) {
                abort_unless($request->isJson(), 415);
            }
            $response = $next($request);
        } catch (Throwable $exception) {
            $response = app(ExceptionHandler::class)->render($request, $exception);
            app(ExceptionHandler::class)->report($exception);
        }
        $response = self::normalize($request, $response);
        $token = $request->attributes->get('catalogue_api_token');
        if ($token instanceof CatalogueApiToken) {
            try {
                $activity = new CatalogueApiActivity;
                $activity->request_id = $request->attributes->get('catalogue_api_request_id');
                $activity->token_id = $token->id;
                $activity->user_id = $token->user_id;
                $activity->route_pattern = 'mcp/catalogue';
                $activity->method = in_array($request->method(), ['GET', 'POST', 'DELETE'], true) ? $request->method() : 'OTHER';
                $activity->status = $response->getStatusCode();
                $activity->duration_ms = min(4294967295, (int) round((hrtime(true) - $started) / 1000000));
                $activity->created_at = now();
                $activity->save();
            } catch (Throwable $exception) {
                Log::warning('Catalogue MCP activity could not be recorded.', ['request_id' => $request->attributes->get('catalogue_api_request_id'), 'exception_type' => $exception::class]);
            }
        }

        return $response;
    }

    public static function normalize(Request $request, Response $response): Response
    {
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $body = json_decode($response->getContent() ?: '{}', true);
            $rpc = is_array($body) && ($body['jsonrpc'] ?? '') === '2.0' && is_array($body['error'] ?? null);
            if (! $rpc || $status >= 500) {
                $id = $request->json('id');
                $headers = [];
                foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Allow'] as $header) {
                    if ($response->headers->has($header)) {
                        $headers[$header] = $response->headers->get($header);
                    }
                }
                $response = response()->json([
                    'jsonrpc' => '2.0', 'id' => is_string($id) || is_int($id) ? $id : null,
                    'error' => ['code' => $status >= 500 ? -32603 : -32600, 'message' => match ($status) {
                        401 => 'A valid catalogue credential is required.',
                        403 => 'This request is not permitted for your account and credential.',
                        405 => 'Use POST for catalogue MCP requests.',
                        413 => 'The MCP request is too large.',
                        415 => 'Use application/json for catalogue MCP requests.',
                        429 => 'Too many catalogue requests.',
                        default => $status >= 500 ? 'The MCP request could not be completed.' : 'Invalid MCP request.',
                    }],
                ], $status, $headers);
            }
        }
        if ($status === 401) {
            $response->headers->set('WWW-Authenticate', CatalogueOAuth::challenge());
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Request-Id', (string) $request->attributes->get('catalogue_api_request_id', Str::uuid7()));

        return $response;
    }
}
