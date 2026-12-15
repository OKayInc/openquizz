<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Identity\CatalogueOAuth;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthClient;
use App\Models\CatalogueOAuthCode;
use App\Models\CatalogueOAuthGrant;
use App\Models\CatalogueOAuthRefreshToken;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogueOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.url' => 'https://quiz.example.test', 'catalogue-api.ip_requests_per_minute' => 1000]);
    }

    public function test_discovery_advertises_only_implemented_confidential_pkce_and_resource_features(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('issuer', 'https://quiz.example.test')
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token'])
            ->assertJsonPath('token_endpoint_auth_methods_supported', ['client_secret_basic', 'client_secret_post'])
            ->assertJsonPath('authorization_response_iss_parameter_supported', true)
            ->assertJsonMissingPath('registration_endpoint');
        $this->getJson('/.well-known/oauth-protected-resource/mcp/catalogue')->assertOk()
            ->assertJsonPath('resource', 'https://quiz.example.test/mcp/catalogue')
            ->assertJsonPath('scopes_supported', ['catalogue:read'])
            ->assertJsonPath('authorization_servers', ['https://quiz.example.test']);
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk()->assertJsonPath('bearer_methods_supported', ['header']);
    }

    public function test_owner_client_registration_shows_secret_once_and_never_stores_it_or_flashes_inputs(): void
    {
        $owner = User::factory()->create(['is_system_owner' => true]);
        $input = ['name' => 'ChatGPT editorial', 'scopes' => ['catalogue:read', 'imports:write'],
            'redirect_uris' => 'https://chat.example.test/callback', 'submission_id' => (string) Str::uuid7(), 'current_password' => 'password'];
        $response = $this->actingAs($owner)->post('/system/mcp-clients', $input)->assertCreated()
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $secret = $response->viewData('secret');
        $client = CatalogueOAuthClient::query()->sole();
        $this->assertTrue(Str::isUuid($client->id, 7));
        $this->assertSame(hash('sha256', $secret), $client->secret_hash);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($secret, json_encode(DB::table('catalogue_oauth_clients')->get()));
        $this->assertStringNotContainsString($secret, json_encode(session()->all()));
        $this->assertStringNotContainsString($secret, json_encode(DB::table('audit_entries')->get()));
        $this->get('/system/mcp-clients')->assertOk()->assertDontSee($secret);
        $this->post('/system/mcp-clients', $input)->assertConflict();
        $this->assertDatabaseCount('catalogue_oauth_clients', 1);
        $this->post('/system/mcp-clients', array_replace($input, ['name' => '', 'api_key' => 'private-api-key', 'client_secret' => 'private-client-secret']))
            ->assertSessionHasErrors('name');
        $this->assertStringNotContainsString('private-api-key', json_encode(session()->all()));
        $this->assertStringNotContainsString('private-client-secret', json_encode(session()->all()));
        $other = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($other)->get('/system/mcp-clients')->assertForbidden();
        $this->post('/system/mcp-clients', $input)->assertForbidden();
    }

    public function test_authorization_binds_consent_code_pkce_callback_resource_and_scope(): void
    {
        [$client, $secret] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$code, $verifier] = $this->code($user, $client);
        $this->assertDatabaseCount('catalogue_api_tokens', 0);
        $tokens = $this->exchange($client, $secret, $code, $verifier)->assertOk()
            ->assertJsonPath('token_type', 'Bearer')->assertJsonPath('scope', 'catalogue:read imports:write generation:write')->json();
        $this->assertLessThanOrEqual(3600, $tokens['expires_in']);
        $service = app(CatalogueApiTokens::class);
        $this->assertNull($service->authenticate($tokens['access_token']));
        $this->assertNull($service->authenticate($tokens['access_token'], 'https://other.example.test/mcp/catalogue'));
        $access = $service->authenticate($tokens['access_token'], CatalogueOAuth::resource());
        $this->assertSame($user->id, $access->user_id);
        $this->assertSame(CatalogueOAuth::resource(), $access->resource);
        $this->withToken($tokens['access_token'])->getJson('/api/v1/capabilities')->assertUnauthorized();
        foreach ([CatalogueOAuthCode::query()->sole(), CatalogueOAuthRefreshToken::query()->sole(), $access] as $record) {
            $this->assertTrue(Str::isUuid($record->id, 7));
            $stored = json_encode($record->getRawOriginal());
            foreach ([$code, $tokens['access_token'], $tokens['refresh_token']] as $plaintext) {
                $this->assertStringNotContainsString($plaintext, $stored);
            }
        }
    }

    #[DataProvider('invalidAuthorizationRequests')]
    public function test_invalid_authorization_parameters_never_redirect_to_a_supplied_callback(array $override): void
    {
        [$client] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$parameters] = $this->authorization($client);
        $response = $this->actingAs($user)->getJson('/oauth/catalogue/authorize?'.http_build_query(array_replace($parameters, $override)));
        $this->assertContains($response->status(), [400, 422]);
        $this->assertFalse($response->headers->has('Location'));
        $this->assertDatabaseCount('catalogue_oauth_codes', 0);
        $this->assertDatabaseCount('catalogue_oauth_grants', 0);
    }

    public static function invalidAuthorizationRequests(): array
    {
        return [
            'callback suffix' => [['redirect_uri' => 'https://chat.example.test/callback/other']],
            'callback query' => [['redirect_uri' => 'https://chat.example.test/callback?next=evil']],
            'resource mismatch' => [['resource' => 'https://other.example.test/mcp/catalogue']],
            'implicit grant' => [['response_type' => 'token']],
            'plain PKCE' => [['code_challenge_method' => 'plain']],
            'short challenge' => [['code_challenge' => 'abc']],
            'scope escalation' => [['scope' => 'catalogue:publish']],
        ];
    }

    public function test_consent_can_be_denied_and_cannot_be_replayed_or_used_by_another_account(): void
    {
        [$client] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$parameters] = $this->authorization($client);
        $response = $this->actingAs($user)->get('/oauth/catalogue/authorize?'.http_build_query($parameters))->assertOk();
        $intent = $response->viewData('intent');
        $redirect = $this->post('/oauth/catalogue/authorize', ['intent' => $intent, 'decision' => 'deny'])->assertRedirect()->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('access_denied', $query['error']);
        $this->assertSame($parameters['state'], $query['state']);
        $this->assertSame(CatalogueOAuth::issuer(), $query['iss']);
        $this->post('/oauth/catalogue/authorize', ['intent' => $intent, 'decision' => 'approve'])->assertStatus(400);
        $this->assertDatabaseCount('catalogue_oauth_codes', 0);
        $response = $this->get('/oauth/catalogue/authorize?'.http_build_query($parameters))->assertOk();
        $other = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($other)->post('/oauth/catalogue/authorize', ['intent' => $response->viewData('intent'), 'decision' => 'approve'])->assertStatus(400);
        $this->assertDatabaseCount('catalogue_oauth_grants', 0);
    }

    public function test_wrong_pkce_or_resource_cannot_spend_code_and_successful_code_is_single_use(): void
    {
        [$client, $secret] = $this->client();
        [$code, $verifier] = $this->code(User::factory()->create(['can_create_events' => true]), $client);
        $this->exchange($client, $secret, $code, str_repeat('z', 64))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->exchange($client, $secret, $code, $verifier, ['resource' => 'https://wrong.example.test'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');
        $this->assertDatabaseCount('catalogue_api_tokens', 0);
        $tokens = $this->exchange($client, $secret, $code, $verifier)->assertOk()->json();
        $this->exchange($client, $secret, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertNull(app(CatalogueApiTokens::class)->authenticate($tokens['access_token'], CatalogueOAuth::resource()));
        $this->refresh($client, $secret, $tokens['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_refresh_rotates_scopes_without_escalation_and_replay_revokes_family_including_schedules(): void
    {
        [$client, $secret] = $this->client();
        [$code, $verifier] = $this->code(User::factory()->create(['can_create_events' => true]), $client);
        $first = $this->exchange($client, $secret, $code, $verifier)->assertOk()->json();
        $access = app(CatalogueApiTokens::class)->authenticate($first['access_token'], CatalogueOAuth::resource());
        $this->refresh($client, $secret, $first['refresh_token'], ['scope' => 'catalogue:write'])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $next = $this->refresh($client, $secret, $first['refresh_token'], ['scope' => 'catalogue:read'])->assertOk()->assertJsonPath('scope', 'catalogue:read')->json();
        $this->assertNotSame($first['refresh_token'], $next['refresh_token']);
        $this->assertFalse(app(CatalogueApiTokens::class)->permitsWork($access, 'generation:write'));
        $this->assertNull(app(CatalogueApiTokens::class)->authenticate($first['access_token'], CatalogueOAuth::resource()));
        $this->assertNotNull(app(CatalogueApiTokens::class)->authenticate($next['access_token'], CatalogueOAuth::resource()));
        $this->assertTrue(app(CatalogueApiTokens::class)->permitsContinuedWork($access, 'generation:write'));
        $this->refresh($client, $secret, $first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertNull(app(CatalogueApiTokens::class)->authenticate($next['access_token'], CatalogueOAuth::resource()));
        $this->assertFalse(app(CatalogueApiTokens::class)->permitsContinuedWork($access, 'generation:write'));
    }

    #[DataProvider('revocations')]
    public function test_client_grant_token_and_account_revocation_invalidate_refresh_and_access(string $kind): void
    {
        [$client, $secret, $owner] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$code, $verifier] = $this->code($user, $client);
        $tokens = $this->exchange($client, $secret, $code, $verifier)->assertOk()->json();
        $grant = CatalogueOAuthGrant::query()->sole();
        $access = CatalogueApiToken::query()->sole();
        match ($kind) {
            'client' => app(CatalogueOAuth::class)->revokeClient($owner, $client),
            'grant' => app(CatalogueOAuth::class)->revokeGrant($user, $grant),
            'token' => app(CatalogueApiTokens::class)->revoke($user, $access),
            'account' => app(CatalogueApiTokens::class)->revokeAll($user),
        };
        $this->assertNull(app(CatalogueApiTokens::class)->authenticate($tokens['access_token'], CatalogueOAuth::resource()));
        $this->assertFalse(app(CatalogueApiTokens::class)->permitsContinuedWork($access, 'generation:write'));
        $this->refresh($client, $secret, $tokens['refresh_token'])->assertStatus($kind === 'client' ? 401 : 400);
    }

    public static function revocations(): array
    {
        return ['client' => ['client'], 'grant' => ['grant'], 'credential' => ['token'], 'account recovery' => ['account']];
    }

    public function test_basic_client_authentication_revocation_and_owner_isolation(): void
    {
        [$client, $secret] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$code, $verifier] = $this->code($user, $client);
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => 'Basic '.base64_encode($client->id.':'.$secret), 'Content-Type' => 'application/x-www-form-urlencoded']);
        $exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource(), 'client_id' => $client->id];
        $this->post('/oauth/catalogue/token', array_replace($exchange, ['client_id' => (string) Str::uuid7()]))
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->post('/oauth/catalogue/token', $exchange + ['client_secret' => $secret])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->assertDatabaseCount('catalogue_api_tokens', 0);
        $tokens = $this->post('/oauth/catalogue/token', $exchange)->assertOk()->json();
        $grant = CatalogueOAuthGrant::query()->sole();
        $this->flushHeaders();
        $other = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($other)->get('/account/integrations')->assertOk()->assertDontSee($client->name);
        $this->delete('/account/integrations/'.$grant->id)->assertNotFound();
        $this->actingAs($user)->get('/account/integrations')->assertOk()->assertSee($client->name)->assertDontSee($tokens['refresh_token']);
        $this->form('/oauth/catalogue/revoke', ['client_id' => $client->id, 'client_secret' => $secret, 'token' => $tokens['refresh_token']])->assertOk();
        $this->assertNotNull($grant->fresh()->revoked_at);
        $this->form('/oauth/catalogue/revoke', ['client_id' => $client->id, 'client_secret' => $secret, 'token' => 'unknown-token'])->assertOk();
    }

    public function test_oauth_endpoint_failures_never_redirect_or_flash_presented_token_secrets(): void
    {
        [$client, $secret] = $this->client();
        $presented = 'private-presented-revocation-token';
        $response = $this->form('/oauth/catalogue/revoke', [
            'client_id' => $client->id, 'client_secret' => $secret, 'token' => [$presented],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_request')
            ->assertDontSee($presented)->assertDontSee($secret)->assertSessionMissing('_old_input');
        $this->assertFalse($response->headers->has('Location'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_expiration_and_live_competition_block_token_exchange(): void
    {
        [$client, $secret] = $this->client();
        $user = User::factory()->create(['can_create_events' => true]);
        [$code, $verifier] = $this->code($user, $client);
        $registration = new EventRegistration;
        $registration->event()->associate(TriviaEvent::factory()->create(['state' => 'live']));
        $registration->user()->associate($user);
        $registration->save();
        $this->exchange($client, $secret, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $registration->delete();
        CatalogueOAuthCode::query()->update(['expires_at' => now()->subSecond()]);
        $this->exchange($client, $secret, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertDatabaseCount('catalogue_api_tokens', 0);
    }

    private function client(): array
    {
        $owner = User::factory()->create(['is_system_owner' => true]);
        $created = app(CatalogueOAuth::class)->createClient($owner, [
            'name' => 'Trusted ChatGPT connection', 'submission_id' => (string) Str::uuid7(),
            'redirect_uris' => ['https://chat.example.test/callback'],
            'scopes' => ['catalogue:read', 'imports:write', 'generation:write'],
        ], 'password');

        return [$created['client'], $created['secret'], $owner];
    }

    private function authorization(CatalogueOAuthClient $client): array
    {
        $verifier = Str::random(64);

        return [[
            'response_type' => 'code', 'client_id' => $client->id, 'redirect_uri' => 'https://chat.example.test/callback',
            'resource' => CatalogueOAuth::resource(), 'scope' => 'catalogue:read imports:write generation:write',
            'state' => ' '.Str::random(40).' ', 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], $verifier];
    }

    private function code(User $user, CatalogueOAuthClient $client): array
    {
        [$parameters, $verifier] = $this->authorization($client);
        $response = $this->actingAs($user)->get('/oauth/catalogue/authorize?'.http_build_query($parameters))->assertOk()
            ->assertSee('Connect '.$client->name)->assertSee('paid AI allowance');
        $approved = $this->post('/oauth/catalogue/authorize', ['intent' => $response->viewData('intent'), 'decision' => 'approve'])->assertRedirect();
        parse_str(parse_url($approved->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame($parameters['state'], $query['state']);
        $this->assertSame(CatalogueOAuth::issuer(), $query['iss']);

        return [$query['code'], $verifier];
    }

    private function exchange(CatalogueOAuthClient $client, string $secret, string $code, string $verifier, array $override = []): TestResponse
    {
        return $this->form('/oauth/catalogue/token', array_replace([
            'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => $secret,
            'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource(),
        ], $override));
    }

    private function refresh(CatalogueOAuthClient $client, string $secret, string $refresh, array $override = []): TestResponse
    {
        return $this->form('/oauth/catalogue/token', array_replace([
            'grant_type' => 'refresh_token', 'client_id' => $client->id, 'client_secret' => $secret,
            'refresh_token' => $refresh, 'resource' => CatalogueOAuth::resource(),
        ], $override));
    }

    private function form(string $url, array $input): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeader('Content-Type', 'application/x-www-form-urlencoded')->post($url, $input);
    }
}
