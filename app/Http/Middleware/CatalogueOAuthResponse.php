<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CatalogueOAuthResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::normalize($request, $next($request));
    }

    public static function normalize(Request $request, Response $response): Response
    {
        if ($response->getStatusCode() >= 500 && ! $request->is('oauth/catalogue/token', 'oauth/catalogue/revoke')) {
            $response = $request->expectsJson()
                ? response()->json(['message' => 'The connection request could not be completed.'], $response->getStatusCode())
                : response('The connection request could not be completed.', $response->getStatusCode());
        }
        if ($request->is('oauth/catalogue/token', 'oauth/catalogue/revoke') && $response->getStatusCode() >= 400) {
            $body = json_decode($response->getContent() ?: '{}', true);
            $known = ['invalid_request', 'invalid_client', 'invalid_grant', 'invalid_scope', 'invalid_target', 'unsupported_grant_type'];
            if (! is_array($body) || ! in_array($body['error'] ?? '', $known, true)) {
                $status = $response->getStatusCode();
                $headers = [];
                foreach (['Retry-After', 'WWW-Authenticate'] as $header) {
                    if ($response->headers->has($header)) {
                        $headers[$header] = $response->headers->get($header);
                    }
                }
                $response = response()->json(['error' => $status >= 500 ? 'server_error' : ($status === 429 ? 'temporarily_unavailable' : 'invalid_request')], $status, $headers);
            }
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
