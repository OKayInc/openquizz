<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Jobs\ProcessCatalogueGeneration;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationSchedule;
use App\Models\CatalogueImportBatch;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueGenerationsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->author = User::factory()->create(['can_create_events' => true]);
        app(CatalogueAiSettings::class)->update(User::factory()->owner()->create(), 'openai', [
            'enabled' => true, 'model' => 'fixture-model', 'api_key' => 'sk-test-generation-credential-never-real',
            'max_batch_size' => 5, 'max_output_tokens' => 4096,
            'daily_request_limit' => 20, 'author_daily_request_limit' => 20, 'max_active_requests' => 5,
        ]);
    }

    private function headers(array $scopes = ['generation:read', 'generation:write'], ?User $actor = null, ?string $key = null): array
    {
        $actor ??= $this->author;
        sort($scopes);
        $identity = $actor->id.'|'.implode(',', $scopes);
        $this->tokens[$identity] ??= app(CatalogueApiTokens::class)->issue($actor, [
            'name' => 'Generation endpoint test', 'scopes' => $scopes,
        ])->plainTextToken;

        return [
            'Authorization' => 'Bearer '.$this->tokens[$identity], 'Accept' => 'application/json',
            ...($key === null ? [] : ['Idempotency-Key' => $key]),
        ];
    }

    private function brief(array $overrides = []): array
    {
        return array_replace([
            'provider_id' => 'openai', 'topic' => 'Private geography generation brief',
            'amount' => 2, 'answer_types' => ['multiple_choice', 'text'],
            'max_output_tokens' => 4096, 'graphics' => 'suggest',
            'reference_text' => 'Private reference text for the model',
        ], $overrides);
    }

    private function generation(?User $actor = null): CatalogueGeneration
    {
        return app(CatalogueGenerations::class)->start($actor ?? $this->author, [
            ...$this->brief(), 'submission_key' => (string) Str::uuid7(),
        ]);
    }

    public function test_discovery_describes_generation_limits_without_disclosing_credentials(): void
    {
        $headers = $this->headers(['generation:write']);
        $this->getJson('/api/v1/capabilities', $headers)->assertOk()
            ->assertJsonPath('data.scopes', ['generation:write'])
            ->assertJsonPath('data.generation.write_scope', 'generation:write')
            ->assertJsonPath('data.generation.read_scope', 'generation:read')
            ->assertJsonPath('data.generation.result', 'private_pending_ai_imports')
            ->assertJsonPath('data.generation.graphics', 'suggestions_only')
            ->assertJsonPath('data.generation.external.scope', 'imports:write')
            ->assertJsonPath('data.limits.max_generation_questions', 10)
            ->assertJsonPath('data.limits.max_generation_interval_hours', 168);
        $response = $this->getJson('/api/v1/providers', $headers)->assertOk()
            ->assertDontSee('sk-test-generation-credential-never-real');
        $provider = collect($response->json('data'))->firstWhere('id', 'openai');
        $this->assertTrue($provider['generation']);
        $this->assertTrue($provider['generation_settings']['configured']);
        $this->assertSame('fixture-model', $provider['generation_settings']['model']);
        $this->assertSame(4096, $provider['generation_settings']['max_output_tokens']);
        $this->assertSame(20, $provider['generation_settings']['daily_request_limit']);
        $this->assertArrayNotHasKey('api_key', $provider['generation_settings']);
        $external = collect($response->json('data'))->firstWhere('id', 'external_ai');
        $this->assertFalse($external['generation']);
        $this->assertNull($external['generation_settings']);
        Http::assertNothingSent();
    }

    public function test_paid_generation_requires_an_explicit_scope_and_returns_only_a_write_receipt(): void
    {
        $key = (string) Str::uuid7();
        $this->postJson('/api/v1/generations', $this->brief())->assertUnauthorized();
        foreach ([['catalogue:write'], ['imports:write'], ['generation:read']] as $scopes) {
            $this->postJson('/api/v1/generations', $this->brief(), $this->headers($scopes, key: $key))->assertForbidden();
        }
        $headers = $this->headers(['generation:write'], key: $key);
        $response = $this->postJson('/api/v1/generations', $this->brief(), $headers)->assertAccepted()
            ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.max_output_tokens', 4096)
            ->assertJsonPath('data.provider_id', 'openai')->assertJsonPath('data.model', 'fixture-model');
        $id = $response->json('data.id');
        $response->assertHeader('Location', route('api.v1.generations.show', $id));
        foreach (['input', 'reference_text', 'provider_snapshot', 'saved_response', 'api_key', 'api_token_id', 'submission_key'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json('data'));
        }
        $response->assertDontSee('Private reference text')->assertDontSee('sk-test-generation-credential-never-real');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNull($response->headers->get('Set-Cookie'));
        $this->postJson('/api/v1/generations', array_reverse($this->brief(), true), $headers)
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/generations', $this->brief(['topic' => 'Another brief']), $headers)->assertConflict();
        $generation = CatalogueGeneration::query()->sole();
        $this->assertNotNull($generation->api_token_id);
        $this->assertSame('api', $generation->origin);
        $this->assertNull($generation->input['country']);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 1);
        $this->getJson('/api/v1/generations/'.$id, $headers)->assertForbidden();
        $this->assertDatabaseCount('catalogue_versions', 0);
        Http::assertNothingSent();
    }

    public function test_read_scope_reveals_only_the_owners_brief_and_lists_safe_bounded_receipts(): void
    {
        $generation = $this->generation();
        $generation->forceFill([
            'saved_response' => ['rows' => [['exact_answer' => 'Saved provider answer must be private']]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 40, 'total_tokens' => 140, 'raw' => 'Hidden response metadata'],
        ])->save();
        $headers = $this->headers(['generation:read']);
        $detail = $this->getJson('/api/v1/generations/'.$generation->id, $headers)->assertOk()
            ->assertJsonPath('data.input.reference_text', $this->brief()['reference_text'])
            ->assertJsonPath('data.usage.total_tokens', 140)->assertJsonMissingPath('data.usage.raw')
            ->assertDontSee('Saved provider answer')->assertDontSee('Hidden response metadata');
        foreach (['saved_response', 'provider_snapshot', 'api_token_id', 'request_hash'] as $field) {
            $this->assertArrayNotHasKey($field, $detail->json('data'));
        }
        $list = $this->getJson('/api/v1/generations?per_page=1&provider_id=openai&status=queued', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)->assertJsonPath('data.0.id', $generation->id)
            ->assertJsonMissingPath('data.0.input')->assertDontSee($this->brief()['reference_text']);
        $list->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next']]);
        foreach (['per_page=101', 'page=10001', 'status=approved', 'unknown=1'] as $query) {
            $this->getJson('/api/v1/generations?'.$query, $headers)->assertUnprocessable();
        }
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $otherHeaders = $this->headers(actor: $outsider);
            $this->getJson('/api/v1/generations/'.$generation->id, $otherHeaders)->assertNotFound();
            $this->getJson('/api/v1/generations', $otherHeaders)->assertOk()->assertJsonCount(0, 'data');
            $this->postJson('/api/v1/generations/'.$generation->id.'/cancel', [], $otherHeaders)->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_generation_rejects_missing_idempotency_and_unknown_authority_or_provider_fields(): void
    {
        $headers = $this->headers(['generation:write']);
        $this->postJson('/api/v1/generations', $this->brief(), $headers)->assertUnprocessable();
        $this->postJson('/api/v1/generations', $this->brief(), [...$headers, 'Idempotency-Key' => 'invalid'])->assertUnprocessable();
        $this->postJson('/api/v1/generations', $this->brief(['submission_key' => (string) Str::uuid7()]), [
            ...$headers, 'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertUnprocessable();
        foreach ([
            'user_id' => (string) Str::uuid7(), 'status' => 'complete', 'model' => 'unconfigured-model',
            'api_key' => 'sk-untrusted-request-key', 'endpoint' => 'https://example.test/generate',
            'provider_snapshot' => ['api_key' => 'injected'], 'requires_enrichment' => false,
            'reviewed_by' => $this->author->id, 'unknown' => 'unexpected',
        ] as $field => $value) {
            $this->postJson('/api/v1/generations', $this->brief([$field => $value]), [
                ...$headers, 'Idempotency-Key' => (string) Str::uuid7(),
            ])->assertUnprocessable();
        }
        $this->assertDatabaseCount('catalogue_generations', 0);
        Queue::assertNotPushed(ProcessCatalogueGeneration::class);
        Http::assertNothingSent();
    }

    public function test_resume_and_cancel_are_scoped_strict_and_do_not_repeat_a_provider_call(): void
    {
        $generation = $this->generation();
        $headers = $this->headers(['generation:write']);
        $readOnly = $this->headers(['generation:read']);
        $base = '/api/v1/generations/'.$generation->id;
        $this->postJson($base.'/cancel', [], $readOnly)->assertForbidden();
        $this->postJson($base.'/resume', ['provider_id' => 'openai'], $headers)->assertUnprocessable();
        $generation->forceFill(['status' => 'paused'])->save();
        $this->postJson($base.'/resume', [], $headers)->assertAccepted()->assertJsonPath('data.status', 'queued')
            ->assertJsonMissingPath('data.input');
        $this->postJson($base.'/cancel', [], $headers)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($base.'/cancel', [], $headers)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($base.'/resume', [], $headers)->assertConflict();
        $generation->forceFill(['status' => 'outcome_unknown'])->save();
        $this->postJson($base.'/resume', [], $headers)->assertConflict();
        $this->assertSame(0, $generation->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_revoked_credentials_and_live_or_paused_participants_cannot_generate(): void
    {
        $headers = $this->headers(key: (string) Str::uuid7());
        $token = CatalogueApiToken::query()->where('user_id', $this->author->id)->sole();
        app(CatalogueApiTokens::class)->revoke($this->author, $token);
        $this->postJson('/api/v1/generations', $this->brief(), $headers)->assertUnauthorized();
        $this->tokens = [];
        $headers = $this->headers(key: (string) Str::uuid7());
        $event = TriviaEvent::factory()->create(['state' => 'live']);
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($this->author);
        $registration->save();
        foreach (['live', 'paused'] as $state) {
            $event->forceFill(['state' => $state])->save();
            $this->postJson('/api/v1/generations', $this->brief(), $headers)->assertForbidden();
            $this->getJson('/api/v1/generations', $headers)->assertForbidden();
            $this->getJson('/api/v1/generation-schedules', $headers)->assertForbidden();
        }
        $this->assertDatabaseCount('catalogue_generations', 0);
        Http::assertNothingSent();
    }

    public function test_external_ai_pushes_use_the_fixed_provider_and_cannot_bypass_pending_ai_review(): void
    {
        $rows = [[
            'prompt' => 'How many sides does a triangle have?', 'answer_type' => 'number', 'exact_answer' => '3',
            'source' => 'An unverified assistant claim', 'licence' => 'CC0 1.0',
        ]];
        $key = (string) Str::uuid7();
        $headers = $this->headers(['imports:write'], key: $key);
        $this->postJson('/api/v1/generations/external', ['questions' => $rows], $this->headers(['generation:write'], key: $key))
            ->assertForbidden();
        $response = $this->postJson('/api/v1/generations/external', ['questions' => $rows], $headers)->assertCreated()
            ->assertJsonPath('data.provider_id', 'external_ai')->assertJsonPath('data.requires_enrichment', true)
            ->assertJsonMissingPath('data.questions')->assertDontSee($rows[0]['prompt']);
        $batch = CatalogueImportBatch::findOrFail($response->json('data.id'));
        $item = $batch->items()->sole();
        $this->assertSame('pending_ai', $item->status);
        $this->assertTrue($item->requires_enrichment);
        $this->assertNull($item->candidate['licence']);
        $this->postJson('/api/v1/generations/external', ['questions' => $rows], $headers)
            ->assertOk()->assertJsonPath('data.id', $batch->id);
        $this->postJson('/api/v1/generations/external', ['questions' => $rows, 'provider_id' => 'json'], $headers)
            ->assertUnprocessable();
        $this->postJson('/api/v1/generations/external', ['questions' => $rows, 'requires_enrichment' => false], $headers)
            ->assertUnprocessable();
        $itemUrl = '/api/v1/imports/'.$batch->id.'/items/'.$item->id;
        $this->getJson($itemUrl, $headers)->assertForbidden();
        $this->getJson($itemUrl, $this->headers(['generation:read']))->assertForbidden();
        $this->getJson($itemUrl, $this->headers(['imports:read']))->assertOk()
            ->assertJsonPath('data.status', 'pending_ai')->assertJsonPath('data.candidate.exact_answer', '3');
        $this->postJson($itemUrl.'/promote', [], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('catalogue_generations', 0);
        Http::assertNothingSent();
    }

    public function test_schedules_are_idempotent_private_and_require_explicit_generation_write_scope(): void
    {
        $brief = $this->brief();
        unset($brief['provider_id']);
        $input = ['name' => 'Weekly geography', 'provider_id' => 'openai', 'interval_hours' => 168, 'active' => false, 'brief' => $brief];
        $headers = $this->headers(['generation:write'], key: (string) Str::uuid7());
        $this->postJson('/api/v1/generation-schedules', $input, $this->headers(['catalogue:write'], key: (string) Str::uuid7()))
            ->assertForbidden();
        $response = $this->postJson('/api/v1/generation-schedules', $input, $headers)->assertCreated()
            ->assertJsonPath('data.active', false)->assertJsonMissingPath('data.brief')->assertDontSee($brief['reference_text']);
        $id = $response->json('data.id');
        $response->assertHeader('Location', route('api.v1.generation-schedules.show', $id));
        $this->postJson('/api/v1/generation-schedules', $input, $headers)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/generation-schedules', array_replace($input, ['name' => 'Changed name']), $headers)->assertConflict();
        $this->getJson('/api/v1/generation-schedules/'.$id, $headers)->assertForbidden();
        $readHeaders = $this->headers(['generation:read']);
        $this->getJson('/api/v1/generation-schedules/'.$id, $readHeaders)->assertOk()
            ->assertJsonPath('data.brief.reference_text', $brief['reference_text'])->assertJsonPath('data.brief.country', null);
        $this->getJson('/api/v1/generation-schedules?per_page=1', $readHeaders)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.brief')->assertDontSee($brief['reference_text']);
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['active' => true], $readHeaders)->assertForbidden();
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['active' => true], $headers)->assertOk()->assertJsonPath('data.active', true);
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['active' => false], $headers)->assertOk()->assertJsonPath('data.active', false);
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['brief' => ['topic' => 'Replacement']], $headers)->assertUnprocessable();
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['provider_id' => 'external_ai'], $headers)->assertUnprocessable();
        $schedule = CatalogueGenerationSchedule::findOrFail($id);
        $this->assertSame($brief['topic'], $schedule->brief['topic']);
        $this->assertNotNull($schedule->api_token_id);
        $other = $this->headers(actor: User::factory()->owner()->create());
        $this->getJson('/api/v1/generation-schedules/'.$id, $other)->assertNotFound();
        $this->patchJson('/api/v1/generation-schedules/'.$id, ['active' => true], $other)->assertNotFound();
        $this->assertDatabaseCount('catalogue_generation_schedules', 1);
        $this->assertDatabaseCount('catalogue_generations', 0);
        Http::assertNothingSent();
    }

    public function test_schedules_reject_unknown_nested_fields_missing_keys_and_unbounded_intervals(): void
    {
        $brief = $this->brief();
        unset($brief['provider_id']);
        $input = ['name' => 'Geography', 'provider_id' => 'openai', 'interval_hours' => 24, 'active' => false, 'brief' => $brief];
        $headers = $this->headers(['generation:write']);
        $this->postJson('/api/v1/generation-schedules', $input, $headers)->assertUnprocessable();
        $headers['Idempotency-Key'] = (string) Str::uuid7();
        $this->postJson('/api/v1/generation-schedules', array_replace($input, ['interval_hours' => 0]), $headers)->assertUnprocessable();
        $this->postJson('/api/v1/generation-schedules', array_replace($input, ['interval_hours' => 169]), $headers)->assertUnprocessable();
        $this->postJson('/api/v1/generation-schedules', array_replace($input, ['brief' => [...$brief, 'api_key' => 'injected']]), $headers)
            ->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_generation_schedules', 0);
        Http::assertNothingSent();
    }
}
