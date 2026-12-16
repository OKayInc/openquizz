<?php

namespace App\Http\Middleware;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthClient;
use App\Models\CatalogueOAuthGrant;
use App\Models\User;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RequireCatalogueApiScope
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $token = $request->attributes->get('catalogue_api_token');
        abort_unless($token instanceof CatalogueApiToken, 401);
        if (! $request->isMethodSafe() && array_intersect($scopes, ['catalogue:write', 'imports:write', 'reviews:request', 'reviews:write', 'generation:write']) !== []) {
            try {
                return DB::transaction(function () use ($request, $next, $scopes, $token): Response {
                    // Credential revocation and password/email changes use this same user lock.
                    // Recheck after acquiring it, so a mutation waiting behind revocation cannot proceed.
                    $user = User::query()->lockForUpdate()->find($token->user_id);
                    if ($user !== null && $token->oauth_grant_id !== null) {
                        $grant = CatalogueOAuthGrant::query()->where('user_id', $user->id)->find($token->oauth_grant_id);
                        if ($grant !== null) {
                            CatalogueOAuthClient::query()->sharedLock()->find($grant->client_id);
                            CatalogueOAuthGrant::query()->lockForUpdate()->find($grant->id);
                        }
                    }
                    $fresh = $user === null ? null : CatalogueApiToken::query()->where('user_id', $user->id)
                        ->lockForUpdate()->find($token->id);
                    abort_unless($fresh !== null && app(CatalogueApiTokens::class)->isUsable($fresh, $request->attributes->get('catalogue_oauth_resource')) && hash_equals($token->token_hash, $fresh->token_hash),
                        401, 'A valid bearer credential is required.', ['WWW-Authenticate' => 'Bearer realm="catalogue"']);
                    $fresh->setRelation('user', $user);
                    $request->attributes->set('catalogue_api_token', $fresh);
                    $request->setUserResolver(fn () => $user);
                    abort_unless(QuestionCatalogue::canBrowse($user) && ! QuestionCatalogue::playing($user), 403);
                    $this->authorize($request, $fresh, $scopes);

                    $response = $next($request);
                    // The routing pipeline renders controller exceptions before returning here.
                    // Re-throw them so the outer transaction can roll back or retry as a whole.
                    if (($response->exception ?? null) instanceof Throwable) {
                        throw $response->exception;
                    }
                    if ($response->getStatusCode() >= 400) {
                        throw new HttpResponseException($response);
                    }

                    return $response;
                }, 3);
            } catch (HttpResponseException $exception) {
                // An explicit error response must also roll back, without changing its contract.
                return $exception->getResponse();
            }
        }
        $this->authorize($request, $token, $scopes);

        return $next($request);
    }

    private function authorize(Request $request, CatalogueApiToken $token, array $scopes): void
    {
        foreach ($scopes as $scope) {
            $request->attributes->set('catalogue_required_scope', $scope);
            abort_unless($token->permits($scope), 403, 'The credential does not grant the required scope.');
        }
    }
}
