<?php

namespace App\Http\Middleware;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthClient;
use App\Models\CatalogueOAuthGrant;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RequireCatalogueApiScope
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $token = $request->attributes->get('catalogue_api_token');
        abort_unless($token instanceof CatalogueApiToken, 401);
        if (! $request->isMethodSafe() && array_intersect($scopes, ['catalogue:write', 'imports:write', 'reviews:request', 'generation:write']) !== []) {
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
                $this->authorize($fresh, $scopes);

                return $next($request);
            }, 3);
        }
        $this->authorize($token, $scopes);

        return $next($request);
    }

    private function authorize(CatalogueApiToken $token, array $scopes): void
    {
        foreach ($scopes as $scope) {
            abort_unless($token->permits($scope), 403, 'The credential does not grant the required scope.');
        }
    }
}
