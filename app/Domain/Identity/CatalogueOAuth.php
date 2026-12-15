<?php

namespace App\Domain\Identity;

use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthClient;
use App\Models\CatalogueOAuthCode;
use App\Models\CatalogueOAuthGrant;
use App\Models\CatalogueOAuthRefreshToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Narrow OAuth authorization-code server for explicitly registered catalogue MCP clients. */
final class CatalogueOAuth
{
    public static function issuer(): string
    {
        $url = rtrim((string) config('app.url'), '/');
        $parts = parse_url($url);
        $local = app()->environment(['local', 'testing']) && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true);
        abort_unless(is_array($parts) && isset($parts['host']) && (($parts['scheme'] ?? '') === 'https' || ($local && ($parts['scheme'] ?? '') === 'http'))
            && ! isset($parts['query']) && ! isset($parts['fragment']) && ! isset($parts['user']) && ! isset($parts['pass']), 503);

        return $url;
    }

    public static function resource(): string
    {
        return self::issuer().'/mcp/catalogue';
    }

    public static function metadataUrl(): string
    {
        return self::issuer().'/.well-known/oauth-protected-resource/mcp/catalogue';
    }

    public static function challenge(string $scope = 'catalogue:read', ?string $error = null): string
    {
        return 'Bearer realm="catalogue-mcp", resource_metadata="'.self::metadataUrl().'", scope="'.$scope.'"'
            .($error === null ? '' : ', error="'.$error.'"');
    }

    public function createClient(User $actor, array $input, #[SensitiveParameter] string $password): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'submission_id' => ['required', 'uuid'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:5'],
            'redirect_uris.*' => ['required', 'string', 'max:2048', 'distinct'],
            'scopes' => ['required', 'array', 'min:1', 'max:'.count(CatalogueApiTokens::SCOPES)],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(CatalogueApiTokens::SCOPES))],
        ])->validate();
        foreach ($data['redirect_uris'] as $uri) {
            $parts = parse_url($uri);
            $local = app()->environment(['local', 'testing']) && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true);
            parse_str($parts['query'] ?? '', $query);
            if (! filter_var($uri, FILTER_VALIDATE_URL) || ! is_array($parts) || ! isset($parts['host'])
                || (($parts['scheme'] ?? '') !== 'https' && ! ($local && ($parts['scheme'] ?? '') === 'http'))
                || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
                || array_intersect(array_keys($query), ['code', 'state', 'error', 'iss']) !== []) {
                throw ValidationException::withMessages(['redirect_uris' => 'Use exact HTTPS callback URLs without fragments, credentials or OAuth response parameters.']);
            }
        }

        return DB::transaction(function () use ($actor, $data, $password): array {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->is_system_owner && $actor->hasVerifiedEmail(), 403);
            if (! Hash::check($password, $actor->password)) {
                throw ValidationException::withMessages(['current_password' => 'The password is incorrect.']);
            }
            abort_if(CatalogueOAuthClient::query()->where('submission_id', $data['submission_id'])->exists(), 409, 'This client was already created. Its secret can only be displayed once.');
            if (CatalogueOAuthClient::query()->whereNull('revoked_at')->count() >= 20) {
                throw ValidationException::withMessages(['name' => 'Revoke an existing client before creating more than 20 active clients.']);
            }
            $client = new CatalogueOAuthClient;
            $client->id = (string) Str::uuid7();
            $secret = 'oqclient_'.$client->id.'_'.bin2hex(random_bytes(32));
            $client->created_by = $actor->id;
            $client->name = trim($data['name']);
            $client->secret_hash = hash('sha256', $secret);
            $client->submission_id = $data['submission_id'];
            $client->redirect_uris = array_values($data['redirect_uris']);
            $client->scopes = array_values($data['scopes']);
            $client->save();
            AuditLog::record('catalogue.oauth_client.created', $actor, subject: $actor);

            return ['client' => $client, 'secret' => $secret];
        }, 3);
    }

    public function authorization(array $input): array
    {
        $data = Validator::make($input, [
            'response_type' => ['required', Rule::in(['code'])],
            'client_id' => ['required', 'uuid'],
            'redirect_uri' => ['required', 'string', 'max:2048'],
            'resource' => ['required', 'string', 'max:2048', Rule::in([self::resource()])],
            'scope' => ['required', 'string', 'max:1000'],
            'state' => ['required', 'string', 'max:2048'],
            'code_challenge' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
            'code_challenge_method' => ['required', Rule::in(['S256'])],
        ])->validate();
        $client = CatalogueOAuthClient::query()->whereNull('revoked_at')->find($data['client_id']);
        abort_unless($client !== null && in_array($data['redirect_uri'], $client->redirect_uris ?? [], true), 400, 'The OAuth client or callback is invalid.');
        $scopes = $this->scopes($data['scope']);
        abort_unless($scopes !== [] && array_diff($scopes, $client->scopes ?? []) === []
            && array_diff($scopes, array_keys(CatalogueApiTokens::SCOPES)) === [], 400, 'The requested OAuth scopes are invalid.');

        return ['client' => $client, 'request' => $data, 'scopes' => $scopes];
    }

    public function approve(User $actor, array $request): string
    {
        return DB::transaction(function () use ($actor, $request): string {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);
            $authorization = $this->authorization($request);
            $client = CatalogueOAuthClient::query()->sharedLock()->findOrFail($authorization['client']->id);
            abort_if($client->revoked_at !== null, 400);
            if (CatalogueOAuthGrant::query()->where('user_id', $actor->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count() >= 10) {
                throw ValidationException::withMessages(['authorization' => 'Revoke an existing connection before approving more than 10 connections.']);
            }
            $grant = new CatalogueOAuthGrant;
            $grant->client_id = $client->id;
            $grant->user_id = $actor->id;
            $grant->resource = self::resource();
            $grant->scopes = $authorization['scopes'];
            $grant->expires_at = now()->addDays(30);
            $grant->save();
            $code = new CatalogueOAuthCode;
            $code->id = (string) Str::uuid7();
            $secret = 'oqcode_'.$code->id.'_'.bin2hex(random_bytes(32));
            $code->grant_id = $grant->id;
            $code->secret_hash = hash('sha256', $secret);
            $code->redirect_uri = $request['redirect_uri'];
            $code->code_challenge = $request['code_challenge'];
            $code->expires_at = now()->addMinutes(5);
            $code->save();
            AuditLog::record('catalogue.oauth_grant.approved', $actor, subject: $actor);

            return $secret;
        }, 3);
    }

    public function authenticateClient(string $id, #[SensitiveParameter] string $secret): ?CatalogueOAuthClient
    {
        if (! Str::isUuid($id) || strlen($secret) > 200) {
            return null;
        }
        $client = CatalogueOAuthClient::query()->find($id);

        return $client !== null && $client->revoked_at === null && hash_equals($client->secret_hash, hash('sha256', $secret)) ? $client : null;
    }

    /** Return OAuth errors as values so replay-triggered family revocation commits. */
    public function exchange(CatalogueOAuthClient $client, #[SensitiveParameter] array $input): array
    {
        if (($input['resource'] ?? null) !== self::resource()) {
            return ['error' => 'invalid_target'];
        }
        $refreshing = ($input['grant_type'] ?? '') === 'refresh_token';
        if (! in_array($input['grant_type'] ?? '', ['authorization_code', 'refresh_token'], true)) {
            return ['error' => 'unsupported_grant_type'];
        }
        $secret = $input[$refreshing ? 'refresh_token' : 'code'] ?? null;
        $id = is_string($secret) ? $this->secretId($secret, $refreshing ? 'oqrefresh' : 'oqcode') : null;
        $record = $id === null ? null : ($refreshing ? CatalogueOAuthRefreshToken::query()->find($id) : CatalogueOAuthCode::query()->find($id));
        $grant = $record === null ? null : CatalogueOAuthGrant::query()->find($record->grant_id);
        if ($grant === null || $grant->client_id !== $client->id || ! hash_equals($record->secret_hash, hash('sha256', $secret))) {
            return ['error' => 'invalid_grant'];
        }

        return DB::transaction(function () use ($client, $input, $refreshing, $record, $grant): array {
            $user = User::query()->lockForUpdate()->find($grant->user_id);
            $client = CatalogueOAuthClient::query()->sharedLock()->find($client->id);
            $grant = CatalogueOAuthGrant::query()->lockForUpdate()->find($grant->id);
            $record = $record->newQuery()->lockForUpdate()->find($record->id);
            if ($user === null || $client === null || $client->revoked_at !== null || $grant === null || ! $grant->isActive()
                || $record === null || ! $record->expires_at?->isFuture() || $grant->resource !== self::resource()
                || ! QuestionCatalogue::canBrowse($user) || QuestionCatalogue::playing($user)) {
                return ['error' => 'invalid_grant'];
            }
            if (! $refreshing) {
                $verifier = $input['code_verifier'] ?? null;
                if (($input['redirect_uri'] ?? null) !== $record->redirect_uri || ! is_string($verifier)
                    || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)
                    || ! hash_equals($record->code_challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))) {
                    return ['error' => 'invalid_grant'];
                }
            }
            if ($record->used_at !== null) {
                $this->revokeGrantRecord($grant);

                return ['error' => 'invalid_grant'];
            }
            $scopes = $refreshing ? $record->scopes : $grant->scopes;
            if (isset($input['scope'])) {
                if (! $refreshing || ! is_string($input['scope'])) {
                    return ['error' => 'invalid_scope'];
                }
                $requested = $this->scopes($input['scope']);
                if ($requested === [] || array_diff($requested, $scopes) !== []) {
                    return ['error' => 'invalid_scope'];
                }
                $scopes = $requested;
            }
            if (array_diff($scopes, $grant->scopes) !== [] || array_diff($scopes, $client->scopes) !== []
                || array_diff($scopes, array_keys(CatalogueApiTokens::SCOPES)) !== []) {
                return ['error' => 'invalid_scope'];
            }
            $record->used_at = now();
            $record->save();
            // Rotation bounds active access tokens. Previously approved schedules rely on the live grant, not this token's expiry.
            CatalogueApiToken::query()->where('oauth_grant_id', $grant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);

            return $this->credentials($grant, $client, $scopes);
        }, 3);
    }

    private function credentials(CatalogueOAuthGrant $grant, CatalogueOAuthClient $client, array $scopes): array
    {
        $token = new CatalogueApiToken;
        $token->id = (string) Str::uuid7();
        $access = 'oqcat_'.$token->id.'_'.bin2hex(random_bytes(32));
        $token->user_id = $grant->user_id;
        $token->oauth_grant_id = $grant->id;
        $token->resource = $grant->resource;
        $token->name = mb_substr('MCP: '.$client->name, 0, 80);
        $token->submission_id = (string) Str::uuid7();
        $token->token_hash = hash('sha256', $access);
        $token->scopes = array_values($scopes);
        $token->requests_per_minute = max(1, min(120, (int) config('catalogue-api.default_requests_per_minute', 60)));
        $token->expires_at = now()->addHour()->min($grant->expires_at);
        $token->save();
        $refresh = new CatalogueOAuthRefreshToken;
        $refresh->id = (string) Str::uuid7();
        $refreshSecret = 'oqrefresh_'.$refresh->id.'_'.bin2hex(random_bytes(32));
        $refresh->grant_id = $grant->id;
        $refresh->secret_hash = hash('sha256', $refreshSecret);
        $refresh->scopes = array_values($scopes);
        $refresh->expires_at = $grant->expires_at;
        $refresh->save();

        return [
            'access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => max(1, (int) now()->diffInSeconds($token->expires_at)),
            'refresh_token' => $refreshSecret, 'scope' => implode(' ', $scopes),
        ];
    }

    public function revokeGrant(User $actor, CatalogueOAuthGrant $grant): void
    {
        DB::transaction(function () use ($actor, $grant): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $grant = CatalogueOAuthGrant::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($grant->id);
            if ($grant->revoked_at === null) {
                $this->revokeGrantRecord($grant);
                AuditLog::record('catalogue.oauth_grant.revoked', $actor, subject: $actor);
            }
        }, 3);
    }

    public function revokeClient(User $actor, CatalogueOAuthClient $client): void
    {
        DB::transaction(function () use ($actor, $client): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->is_system_owner && $actor->hasVerifiedEmail(), 403);
            $client = CatalogueOAuthClient::query()->lockForUpdate()->findOrFail($client->id);
            if ($client->revoked_at === null) {
                $client->revoked_at = now();
                $client->save();
                // Authentication checks the client on every call, including outstanding refresh credentials.
                AuditLog::record('catalogue.oauth_client.revoked', $actor, subject: $actor);
            }
        }, 3);
    }

    public function revokePresentedToken(CatalogueOAuthClient $client, #[SensitiveParameter] string $secret): void
    {
        $id = $this->secretId($secret, 'oqrefresh');
        $record = $id === null ? null : CatalogueOAuthRefreshToken::query()->find($id);
        $grantId = $record?->grant_id;
        if ($record === null) {
            $id = $this->secretId($secret, 'oqcat');
            $record = $id === null ? null : CatalogueApiToken::query()->find($id);
            $grantId = $record?->oauth_grant_id;
        }
        $hash = $record instanceof CatalogueApiToken ? $record->token_hash : $record?->secret_hash;
        $grant = $grantId === null ? null : CatalogueOAuthGrant::query()->find($grantId);
        if ($grant !== null && $grant->client_id === $client->id && is_string($hash) && hash_equals($hash, hash('sha256', $secret))) {
            $user = User::query()->find($grant->user_id);
            if ($user !== null) {
                $this->revokeGrant($user, $grant);
            }
        }
    }

    public function revokeGrantRecord(CatalogueOAuthGrant $grant): void
    {
        $grant->revoked_at = now();
        $grant->save();
        CatalogueApiToken::query()->where('oauth_grant_id', $grant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    private function secretId(#[SensitiveParameter] string $secret, string $prefix): ?string
    {
        return preg_match('/\A'.$prefix.'_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})_[0-9a-f]{64}\z/', $secret, $matches) ? $matches[1] : null;
    }

    private function scopes(string $value): array
    {
        return array_values(array_unique(array_filter(explode(' ', trim($value)), fn (string $scope): bool => $scope !== '')));
    }
}
