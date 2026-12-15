<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Http\Controllers\Api\V1\CatalogueQuestionController;
use App\Http\Middleware\AuthenticateCatalogueApi;
use App\Http\Middleware\CatalogueApiResponse;
use App\Http\Middleware\RequireCatalogueApiScope;
use App\Models\CatalogueApiActivity;
use App\Models\CatalogueApiToken;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class CatalogueApiTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Route::middleware([CatalogueApiResponse::class, AuthenticateCatalogueApi::class,
            RequireCatalogueApiScope::class.':catalogue:read',
        ])->get('/api/auth-test/{resource}', fn (Request $request) => response()->json(['user_id' => $request->user()->id]));
    }

    public function test_web_issuance_requires_password_and_displays_a_hashed_credential_only_once(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $input = $this->issuanceInput();
        $this->actingAs($user)->post(route('account.api-tokens.store'), $input + ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseCount('catalogue_api_tokens', 0);

        $created = $this->post(route('account.api-tokens.store'), $input + ['current_password' => 'password'])
            ->assertCreated()->assertViewIs('identity.api-token-created');
        $plaintext = $created->viewData('plainTextToken');
        $token = CatalogueApiToken::query()->sole();
        $this->assertTrue(Str::isUuid($token->id, 7));
        $this->assertSame(hash('sha256', $plaintext), $token->token_hash);
        $this->assertSame(['catalogue:read'], $token->scopes);
        $this->assertEqualsWithDelta(90, now()->diffInDays($token->expires_at), 0.01);
        $this->assertStringNotContainsString($plaintext, json_encode(DB::table('catalogue_api_tokens')->get()));
        $this->assertStringNotContainsString($plaintext, json_encode(DB::table('audit_entries')->get()));
        $this->assertStringNotContainsString($plaintext, json_encode(session()->all()));
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->assertArrayNotHasKey('submission_id', $token->toArray());
        $this->assertStringContainsString('no-store', $created->headers->get('Cache-Control'));
        $created->assertHeader('Referrer-Policy', 'no-referrer');

        $this->get(route('account.api-tokens.index'))->assertOk()->assertDontSee($plaintext);
        $this->post(route('account.api-tokens.store'), $input + ['current_password' => 'password'])->assertConflict();
        $this->assertDatabaseCount('catalogue_api_tokens', 1);
    }

    public function test_token_management_is_verified_and_own_only_but_revocation_survives_role_loss(): void
    {
        $this->get(route('account.api-tokens.index'))->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create(['can_create_events' => true]);
        $this->actingAs($unverified)->get(route('account.api-tokens.index'))->assertRedirect(route('verification.notice'));

        $owner = User::factory()->create(['can_create_events' => true]);
        $other = User::factory()->create(['can_create_events' => true]);
        $tokens = app(CatalogueApiTokens::class);
        $mine = $tokens->issue($owner, ['name' => 'My integration', 'scopes' => ['catalogue:read']]);
        $theirs = $tokens->issue($other, ['name' => 'Other private integration', 'scopes' => ['catalogue:read']]);
        $owner->forceFill(['can_create_events' => false])->save();

        $this->actingAs($owner)->get(route('account.api-tokens.index'))
            ->assertOk()->assertSee('My integration')->assertDontSee('Other private integration');
        $this->post(route('account.api-tokens.store'), $this->issuanceInput() + ['current_password' => 'password'])->assertForbidden();
        $this->delete(route('account.api-tokens.destroy', $theirs->token))->assertNotFound();
        $this->delete(route('account.api-tokens.destroy', $mine->token))->assertRedirect(route('account.api-tokens.index'));
        $this->delete(route('account.api-tokens.destroy', $mine->token))->assertRedirect(route('account.api-tokens.index'));
        $this->assertNotNull($mine->token->fresh()->revoked_at);
        $this->assertNull($theirs->token->fresh()->revoked_at);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'catalogue.api_token.revoked')->count());
    }

    #[DataProvider('invalidCredentials')]
    public function test_issuance_rejects_unknown_scopes_and_unbounded_credentials(array $invalid): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $this->expectException(ValidationException::class);
        app(CatalogueApiTokens::class)->issue($user, array_replace($this->issuanceInput(), $invalid));
    }

    public static function invalidCredentials(): array
    {
        return [
            'wildcard' => [['scopes' => ['*']]],
            'publication permission' => [['scopes' => ['catalogue:publish']]],
            'empty scopes' => [['scopes' => []]],
            'repeated scopes' => [['scopes' => ['catalogue:read', 'catalogue:read']]],
            'zero expiry' => [['expires_in_days' => 0]],
            'long expiry' => [['expires_in_days' => 366]],
            'zero limit' => [['requests_per_minute' => 0]],
            'large limit' => [['requests_per_minute' => 121]],
        ];
    }

    public function test_active_credential_limit_allows_replacement_after_revocation(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueApiTokens::class);
        for ($i = 0; $i < 10; $i++) {
            $service->issue($user, ['name' => 'Integration '.$i, 'scopes' => ['catalogue:read']]);
        }
        try {
            $service->issue($user, ['name' => 'One too many', 'scopes' => ['catalogue:read']]);
            $this->fail('The active-credential limit was not enforced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }
        $this->assertDatabaseCount('catalogue_api_tokens', 10);
        $service->revoke($user, CatalogueApiToken::query()->firstOrFail());
        $service->issue($user, ['name' => 'Replacement', 'scopes' => ['catalogue:read']]);
        $this->assertDatabaseCount('catalogue_api_tokens', 11);
    }

    public function test_api_does_not_accept_sessions_query_strings_cookies_or_malformed_authorization(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, ['name' => 'Read', 'scopes' => ['catalogue:read']]);
        $this->actingAs($user)->getJson('/api/auth-test/example')->assertUnauthorized();
        $this->getJson('/api/auth-test/example?api_token='.$issued->plainTextToken)->assertUnauthorized();
        $this->withCookie('api_token', $issued->plainTextToken)->getJson('/api/auth-test/example')->assertUnauthorized();
        foreach (['bearer '.$issued->plainTextToken, 'Bearer '.$issued->plainTextToken.',other', 'Bearer '.$issued->plainTextToken.' invalid'] as $header) {
            $this->withHeader('Authorization', $header)->getJson('/api/auth-test/example')
                ->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="catalogue"');
        }
        $this->assertDatabaseCount('catalogue_api_activities', 0);
        $this->withToken($issued->plainTextToken)->getJson('/api/auth-test/example')->assertOk()->assertJsonPath('user_id', $user->id);
    }

    public function test_authentication_and_permissions_are_reloaded_between_requests(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $secondUser = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueApiTokens::class);
        $issued = $service->issue($user, ['name' => 'First', 'scopes' => ['catalogue:read']]);
        $other = $service->issue($secondUser, ['name' => 'Second', 'scopes' => ['catalogue:read']]);
        $this->withToken($issued->plainTextToken)->getJson('/api/auth-test/example')->assertOk()->assertJsonPath('user_id', $user->id);
        $this->withToken($other->plainTextToken)->getJson('/api/auth-test/example')->assertOk()->assertJsonPath('user_id', $secondUser->id);

        $user->forceFill(['can_create_events' => false])->save();
        $this->withToken($issued->plainTextToken)->getJson('/api/auth-test/example')->assertForbidden();
        $user->forceFill(['can_create_events' => true, 'email_verified_at' => null])->save();
        $this->getJson('/api/auth-test/example')->assertForbidden();
        $user->forceFill(['email_verified_at' => now()])->save();
        $issued->token->forceFill(['scopes' => ['imports:read']])->save();
        $this->getJson('/api/auth-test/example')->assertForbidden();
        $issued->token->forceFill(['scopes' => ['catalogue:read']])->save();
        $this->getJson('/api/auth-test/example')->assertOk();

        $issued->token->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->getJson('/api/auth-test/example')->assertUnauthorized();
        $issued->token->forceFill(['expires_at' => now()->addDay()])->save();
        $service->revoke($user, $issued->token);
        $this->getJson('/api/auth-test/example')->assertUnauthorized();
        $this->withToken($other->plainTextToken)->getJson('/api/auth-test/example')->assertOk();
        $tampered = substr($other->plainTextToken, 0, -1).(str_ends_with($other->plainTextToken, '0') ? '1' : '0');
        $this->withToken($tampered)->getJson('/api/auth-test/example')->assertUnauthorized();
    }

    public function test_rate_limits_apply_per_credential_across_an_accounts_credentials_and_before_authentication(): void
    {
        config(['catalogue-api.owner_requests_per_minute' => 3, 'catalogue-api.ip_requests_per_minute' => 5]);
        $user = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueApiTokens::class);
        $first = $service->issue($user, ['name' => 'First', 'scopes' => ['catalogue:read'], 'requests_per_minute' => 1]);
        $second = $service->issue($user, ['name' => 'Second', 'scopes' => ['catalogue:read']]);
        $this->withToken($first->plainTextToken)->getJson('/api/auth-test/example')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $this->getJson('/api/auth-test/example')->assertStatus(429)->assertHeader('Retry-After');
        $this->withToken($second->plainTextToken)->getJson('/api/auth-test/example')->assertOk();
        $this->getJson('/api/auth-test/example')->assertStatus(429);
        $this->withHeader('Authorization', 'invalid')->getJson('/api/auth-test/example')->assertUnauthorized();
        $this->getJson('/api/auth-test/example')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('catalogue_api_activities', 4);
    }

    #[DataProvider('ineligibleAccounts')]
    public function test_recognized_credentials_still_consume_their_limits_when_account_access_is_blocked(string $reason): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, [
            'name' => 'Bounded integration', 'scopes' => ['catalogue:read'], 'requests_per_minute' => 1,
        ]);
        if ($reason === 'role') {
            $user->forceFill(['can_create_events' => false])->save();
        } else {
            $this->makeCompetitor($user);
        }

        $this->withToken($issued->plainTextToken)->getJson('/api/auth-test/example')->assertForbidden();
        $this->getJson('/api/auth-test/example')->assertStatus(429)->assertHeader('X-RateLimit-Limit', '1');
    }

    public static function ineligibleAccounts(): array
    {
        return ['author permission removed' => ['role'], 'competing' => ['playing']];
    }

    #[DataProvider('changedMutationCredentials')]
    public function test_mutations_recheck_credentials_and_account_authority_after_initial_authentication(string $change, int $status): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueApiTokens::class);
        $issued = $service->issue($user, ['name' => 'Question editor', 'scopes' => ['catalogue:write']]);
        $this->app->instance(ChangeCatalogueCredentialBeforeScope::class, new ChangeCatalogueCredentialBeforeScope(
            function () use ($change, $user, $issued, $service): void {
                match ($change) {
                    'revoke' => $service->revoke($user, $issued->token),
                    'expire' => $issued->token->forceFill(['expires_at' => now()->subSecond()])->save(),
                    'scope' => $issued->token->forceFill(['scopes' => ['catalogue:read']])->save(),
                    'role' => $user->forceFill(['can_create_events' => false])->save(),
                    'verification' => $user->forceFill(['email_verified_at' => null])->save(),
                    'playing' => $this->makeCompetitor($user),
                };
            },
        ));
        Route::middleware([
            CatalogueApiResponse::class, AuthenticateCatalogueApi::class, ChangeCatalogueCredentialBeforeScope::class,
            RequireCatalogueApiScope::class.':catalogue:write',
        ])->post('/api/auth-write-test', [CatalogueQuestionController::class, 'store']);
        $transactionLevel = DB::transactionLevel();

        $response = $this->withToken($issued->plainTextToken)->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/auth-write-test', [
                'prompt' => 'This question must not be saved.', 'answer_type' => 'text', 'exact_answer' => 'Blocked',
            ])->assertStatus($status);
        if ($status === 401) {
            $response->assertHeader('WWW-Authenticate', 'Bearer realm="catalogue"');
        }
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertSame($transactionLevel, DB::transactionLevel());
    }

    public static function changedMutationCredentials(): array
    {
        return [
            'credential revoked' => ['revoke', 401],
            'credential expired' => ['expire', 401],
            'scope removed' => ['scope', 403],
            'author permission removed' => ['role', 403],
            'verification removed' => ['verification', 403],
            'competition started' => ['playing', 403],
        ];
    }

    public function test_activity_uses_fixed_route_patterns_and_never_stores_payload_secrets_or_ip_addresses(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, ['name' => 'Question editor', 'scopes' => ['catalogue:read']]);
        $privateId = (string) Str::uuid7();
        $response = $this->withToken($issued->plainTextToken)->getJson('/api/auth-test/'.$privateId.'?answer=private-answer&token='.$issued->plainTextToken)
            ->assertOk()->assertHeader('X-Request-Id')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $activity = CatalogueApiActivity::query()->sole();
        $this->assertSame($response->headers->get('X-Request-Id'), $activity->request_id);
        $this->assertSame('api/auth-test/{resource}', $activity->route_pattern);
        $this->assertSame($issued->token->id, $activity->token_id);
        $this->assertSame($user->id, $activity->user_id);
        $this->assertTrue(Str::isUuid($activity->id, 7));
        $this->assertTrue(Str::isUuid($activity->request_id, 7));
        $this->assertNotNull($issued->token->fresh()->last_used_at);
        $stored = $activity->toJson();
        foreach ([$privateId, 'private-answer', $issued->plainTextToken, '127.0.0.1', 'Authorization'] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $stored);
        }
        $this->actingAs($user)->get(route('account.api-tokens.index'))->assertOk()->assertSee($activity->request_id);
        $other = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($other)->get(route('account.api-tokens.index'))->assertOk()->assertDontSee($activity->request_id);
    }

    public function test_api_errors_stay_json_and_private_even_with_debug_enabled(): void
    {
        config(['app.debug' => true]);
        Log::spy();
        Route::middleware([CatalogueApiResponse::class, AuthenticateCatalogueApi::class])
            ->get('/api/auth-error-test', fn () => throw new RuntimeException('private-answer-and-secret'));
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, ['name' => 'Read', 'scopes' => ['catalogue:read']]);
        $response = $this->withToken($issued->plainTextToken)->get('/api/auth-error-test')->assertStatus(500)
            ->assertJsonPath('message', 'The API could not complete this request.')
            ->assertJsonMissingPath('exception')->assertJsonMissingPath('trace')->assertDontSee('private-answer-and-secret');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'private-answer-and-secret'));
        $this->get('/api/not-an-endpoint')->assertNotFound()->assertHeader('X-Request-Id')
            ->assertJsonPath('message', 'The requested resource was not found.')->assertJsonMissingPath('exception');
    }

    #[DataProvider('credentialChanges')]
    public function test_account_credential_changes_revoke_all_existing_integrations(string $change): void
    {
        Notification::fake();
        $user = User::factory()->create(['can_create_events' => true]);
        $service = app(CatalogueApiTokens::class);
        $first = $service->issue($user, ['name' => 'First', 'scopes' => ['catalogue:read']]);
        $second = $service->issue($user, ['name' => 'Second', 'scopes' => ['imports:read']]);
        if ($change === 'email') {
            $this->actingAs($user)->patch('/account', [
                'name' => $user->name, 'email' => 'changed@example.test', 'current_password' => 'password',
            ])->assertRedirect(route('verification.notice'));
        } elseif ($change === 'password') {
            $this->actingAs($user)->put('/account/password', [
                'current_password' => 'password', 'password' => 'new-long-password', 'password_confirmation' => 'new-long-password',
            ])->assertRedirect(route('login'));
        } else {
            $this->post('/reset-password', [
                'token' => Password::createToken($user), 'email' => $user->email,
                'password' => 'reset-long-password', 'password_confirmation' => 'reset-long-password',
            ])->assertRedirect(route('login'));
        }
        $this->assertNotNull($first->token->fresh()->revoked_at);
        $this->assertNotNull($second->token->fresh()->revoked_at);
        $this->assertNull($service->authenticate($first->plainTextToken));
        $this->assertNull($service->authenticate($second->plainTextToken));
    }

    public static function credentialChanges(): array
    {
        return ['email' => ['email'], 'password' => ['password'], 'reset' => ['reset']];
    }

    public function test_noncredential_profile_changes_preserve_integrations(): void
    {
        $user = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($user, ['name' => 'Read', 'scopes' => ['catalogue:read']]);
        $this->actingAs($user)->patch('/account', [
            'name' => 'New display name', 'email' => $user->email, 'current_password' => 'password',
        ])->assertRedirect();
        $this->assertNull($issued->token->fresh()->revoked_at);
    }

    private function issuanceInput(): array
    {
        return ['name' => 'My integration', 'scopes' => ['catalogue:read'], 'submission_id' => (string) Str::uuid7()];
    }

    private function makeCompetitor(User $user): void
    {
        $event = TriviaEvent::factory()->create(['state' => 'live']);
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($user);
        $registration->save();
    }
}

/** Deterministically models a lifecycle change after initial authentication, before the mutation boundary. */
final class ChangeCatalogueCredentialBeforeScope
{
    public function __construct(private readonly Closure $change) {}

    public function handle(Request $request, Closure $next): Response
    {
        ($this->change)();

        return $next($request);
    }
}
