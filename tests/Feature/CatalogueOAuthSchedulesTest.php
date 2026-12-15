<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Identity\CatalogueOAuth;
use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueGenerationSchedules;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueOAuthGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogueOAuthSchedulesTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('stoppedGrants')]
    public function test_recurring_work_survives_access_rotation_but_stops_with_the_grant(string $stop): void
    {
        config(['app.url' => 'https://quiz.example.test']);
        Queue::fake();
        Http::preventStrayRequests();
        $owner = User::factory()->owner()->create();
        $author = User::factory()->create(['can_create_events' => true]);
        app(CatalogueAiSettings::class)->update($owner, 'openai', [
            'enabled' => true, 'model' => 'fixture-model', 'api_key' => 'sk-test-oauth-schedule-not-real',
            'max_batch_size' => 1, 'max_output_tokens' => 1024,
            'daily_request_limit' => 5, 'author_daily_request_limit' => 5, 'max_active_requests' => 2,
        ]);
        $oauth = app(CatalogueOAuth::class);
        $client = $oauth->createClient($owner, ['name' => 'Scheduled native generation',
            'redirect_uris' => ['https://chat.example.test/callback'], 'scopes' => ['generation:write'],
            'submission_id' => (string) Str::uuid7()], 'password')['client'];
        $verifier = Str::random(64);
        $code = $oauth->approve($author, ['response_type' => 'code', 'client_id' => $client->id,
            'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource(),
            'scope' => 'generation:write', 'state' => Str::random(40), 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')]);
        $credentials = $oauth->exchange($client, ['grant_type' => 'authorization_code', 'code' => $code,
            'code_verifier' => $verifier, 'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource()]);
        $access = app(CatalogueApiTokens::class)->authenticate($credentials['access_token'], CatalogueOAuth::resource());
        $schedules = app(CatalogueGenerationSchedules::class);
        $schedule = $schedules->save($author, null, ['name' => 'Daily shapes', 'provider_id' => 'openai',
            'interval_hours' => 1, 'active' => true, 'submission_key' => (string) Str::uuid7(),
            'brief' => ['topic' => 'Simple shapes', 'amount' => 1, 'max_output_tokens' => 1024]], $access);
        $rotated = $oauth->exchange($client, ['grant_type' => 'refresh_token',
            'refresh_token' => $credentials['refresh_token'], 'resource' => CatalogueOAuth::resource()]);
        $this->assertArrayHasKey('access_token', $rotated);
        $this->assertNotNull($access->fresh()->revoked_at);
        $this->travel(61)->minutes();
        $this->assertFalse(app(CatalogueApiTokens::class)->permitsWork($access, 'generation:write'));
        $this->assertTrue(app(CatalogueApiTokens::class)->permitsContinuedWork($access, 'generation:write'));
        $this->assertSame(1, $schedules->dispatchDue());
        $generation = CatalogueGeneration::query()->where('schedule_id', $schedule->id)->sole();
        $this->assertSame('schedule_api', $generation->origin);
        $this->assertSame($access->id, $generation->api_token_id);
        Http::fake([OpenAiProvider::ENDPOINT => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '60'])]);
        app(CatalogueGenerations::class)->process($generation->id);
        $this->assertSame('waiting', $generation->fresh()->status);
        $this->assertSame(1, $generation->fresh()->attempts);
        Http::assertSentCount(1);
        $grant = CatalogueOAuthGrant::query()->findOrFail($access->oauth_grant_id);
        match ($stop) {
            'grant' => $oauth->revokeGrant($author, $grant),
            'client' => $oauth->revokeClient($owner, $client),
            'expiry' => $grant->forceFill(['expires_at' => now()->subSecond()])->save(),
        };
        $schedule->forceFill(['next_run_at' => now()->subSecond()])->save();
        $this->assertSame(0, $schedules->dispatchDue());
        $this->assertFalse($schedule->fresh()->active);
        $this->assertNotNull($schedule->fresh()->error_message);
        $this->assertDatabaseCount('catalogue_generations', 1);
        app(CatalogueGenerations::class)->process($generation->id);
        $this->assertSame('paused', $generation->fresh()->status);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public static function stoppedGrants(): array
    {
        return ['grant revoked' => ['grant'], 'client revoked' => ['client'], 'grant expired' => ['expiry']];
    }
}
