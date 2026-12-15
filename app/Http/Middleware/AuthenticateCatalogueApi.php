<?php

namespace App\Http\Middleware;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiToken;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateCatalogueApi
{
    public function __construct(private readonly CatalogueApiTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        // No cookie, session, query parameter or ambient guard can authenticate this API.
        $request->setUserResolver(fn () => null);
        $ipKey = 'catalogue-api:ip:'.hash_hmac('sha256', $request->ip() ?? 'unknown', (string) config('app.key'));
        $this->consume($ipKey, max(1, (int) config('catalogue-api.ip_requests_per_minute', 300)));

        $authorization = $request->header('Authorization', '');
        if (! is_string($authorization) || ! preg_match('/\ABearer (oqcat_[0-9a-f-]{36}_[0-9a-f]{64})\z/', $authorization, $matches)) {
            $this->unauthenticated();
        }
        $token = $this->tokens->authenticate($matches[1], $request->attributes->get('catalogue_oauth_resource'));
        if ($token === null) {
            $this->unauthenticated();
        }

        $request->attributes->set('catalogue_api_token', $token);
        $user = $token->user;
        $request->setUserResolver(fn () => $user);
        $this->consume('catalogue-api:owner:'.$user->id, max(1, (int) config('catalogue-api.owner_requests_per_minute', 120)));
        $limit = max(1, min(120, $token->requests_per_minute));
        $remaining = $this->consume('catalogue-api:token:'.$token->id, $limit);
        abort_unless(QuestionCatalogue::canBrowse($user), 403);
        abort_if(QuestionCatalogue::playing($user), 403, 'Catalogue integrations are unavailable while you are competing in a live or paused event.');
        if ($token->last_used_at === null || $token->last_used_at->lessThanOrEqualTo(now()->subMinute())) {
            CatalogueApiToken::query()->whereKey($token->id)->whereNull('revoked_at')->where('expires_at', '>', now())
                ->update(['last_used_at' => now()]);
        }

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $remaining));

        return $response;
    }

    private function consume(string $key, int $limit): int
    {
        // increment() uses the cache's atomic counter; checking then incrementing permits bursts over the cap.
        $attempts = RateLimiter::increment($key, 60);
        if ($attempts > $limit) {
            throw new HttpResponseException(response()->json(['message' => 'Too many API requests.'], 429, [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($key)),
                'X-RateLimit-Limit' => (string) $limit,
                'X-RateLimit-Remaining' => '0',
            ]));
        }

        return $limit - $attempts;
    }

    private function unauthenticated(): never
    {
        throw new HttpResponseException(response()->json(['message' => 'A valid bearer credential is required.'], 401, [
            'WWW-Authenticate' => 'Bearer realm="catalogue"',
        ]));
    }
}
