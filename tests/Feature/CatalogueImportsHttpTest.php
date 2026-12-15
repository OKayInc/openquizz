<?php

namespace Tests\Feature;

use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Jobs\ProcessCatalogueImport;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueProviderSetting;
use App\Models\CatalogueVersion;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueImportsHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function question(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'How many sides does a triangle have?',
            'answer_type' => 'number', 'exact_answer' => '3',
            'source' => 'Original test question', 'licence' => 'CC0 1.0',
        ], $overrides);
    }

    private function file(array $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('source-questions.json', json_encode(['questions' => $rows]));
    }

    private function stage(array $rows, ?string $key = null, ?User $actor = null): CatalogueImportBatch
    {
        $response = $this->actingAs($actor ?? $this->author)->post(route('catalogue.imports.store-file'), [
            'provider_id' => 'json', 'submission_key' => $key ?? (string) Str::uuid7(),
            'file' => $this->file($rows), 'import_source' => 'file',
            'user_id' => (string) Str::uuid7(), 'status' => 'published',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueImportBatch::findOrFail(basename($response->headers->get('Location')));
    }

    public function test_import_screens_require_a_verified_catalogue_author_but_no_event(): void
    {
        $url = route('catalogue.imports.create');
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->unverified()->create(['can_create_events' => true]))
            ->get($url)->assertRedirect(route('verification.notice'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->post(route('catalogue.imports.store-file'), [
            'provider_id' => 'json', 'file' => $this->file([$this->question()]),
            'submission_key' => (string) Str::uuid7(),
        ])->assertForbidden();

        $this->actingAs($this->author)->get($url)->assertOk()->assertSee('Fetch for later AI review');
        $this->get(route('catalogue.imports.index'))->assertOk();
        $this->get(route('catalogue.index'))->assertOk()->assertSee(route('catalogue.imports.index'));
        $this->assertDatabaseCount('trivia_events', 0);
        $this->assertDatabaseCount('catalogue_provider_settings', 0);
        Http::assertNothingSent();
    }

    public function test_all_downloaded_templates_can_be_uploaded_and_only_stage_private_rows(): void
    {
        foreach (['csv', 'json', 'xlsx'] as $provider) {
            $template = $this->actingAs($this->author)
                ->get(route('catalogue.imports.templates', $provider))
                ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('attachment;', $template->headers->get('Content-Disposition'));
            $response = $this->post(route('catalogue.imports.store-file'), [
                'provider_id' => $provider, 'submission_key' => (string) Str::uuid7(),
                'file' => UploadedFile::fake()->createWithContent('questions.'.$provider, $template->getContent()),
            ])->assertSessionHasNoErrors()->assertRedirect();
            $batch = CatalogueImportBatch::findOrFail(basename($response->headers->get('Location')));
            $this->assertSame('complete', $batch->status);
            $this->assertSame(1, $batch->valid_count);
            $this->assertSame('pending_review', $batch->items()->sole()->status);
            $this->assertSame($this->author->id, $batch->user_id);
            $this->assertTrue(Str::isUuid($batch->id, 7));
        }
        $this->assertDatabaseCount('catalogue_import_items', 3);
        $this->assertDatabaseCount('catalogue_versions', 0);
        Http::assertNothingSent();
    }

    public function test_raw_and_candidate_content_is_escaped_and_private_even_from_a_system_owner(): void
    {
        $prompt = '<img src=x onerror=alert(1)> How many sides?';
        $batch = $this->stage([$this->question(['prompt' => $prompt, 'source' => 'javascript:alert(2)'])]);
        $item = $batch->items()->sole();
        $url = route('catalogue.imports.items.show', [$batch, $item]);
        $page = $this->get($url)->assertOk()->assertSee($prompt)->assertDontSee($prompt, false);
        $this->assertStringContainsString('private', $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $page->assertDontSee('href="javascript:', false);

        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $this->actingAs($outsider)->get($url)->assertNotFound();
            $this->get(route('catalogue.imports.show', $batch))->assertNotFound();
            $this->get(route('catalogue.imports.index'))->assertOk()->assertDontSee('source-questions.json');
            $this->post(route('catalogue.imports.actions', $batch), [
                'action' => 'promote', 'item_ids' => [$item->id],
            ])->assertNotFound();
        }
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_upload_and_promotion_retries_return_the_existing_private_records(): void
    {
        $rows = [$this->question()];
        $key = (string) Str::uuid7();
        $batch = $this->stage($rows, $key);
        $again = $this->stage($rows, $key);
        $this->assertSame($batch->id, $again->id);
        $this->post(route('catalogue.imports.store-file'), [
            'provider_id' => 'json', 'submission_key' => $key,
            'file' => $this->file([$this->question(['exact_answer' => '4'])]),
        ])->assertConflict();
        $this->assertDatabaseCount('catalogue_import_batches', 1);

        $item = $batch->items()->sole();
        foreach ([1, 2] as $attempt) {
            $this->post(route('catalogue.imports.actions', $batch), [
                'action' => 'promote', 'item_ids' => [$item->id],
                'status' => 'pending_review', 'from_item' => true,
                'candidate' => ['prompt' => 'Injected replacement'], 'is_system_owner' => true,
            ])->assertSessionHasNoErrors()->assertRedirect(route('catalogue.imports.items.show', [$batch, $item]));
        }
        $version = CatalogueVersion::query()->sole();
        $this->assertSame('private', $version->status);
        $this->assertSame($this->author->id, $version->item->owner_id);
        $this->assertSame($rows[0]['prompt'], $version->prompt);
        $this->assertNull($version->country);
        $this->assertNull($version->education_level);
        $this->assertSame([], $version->audience_tags);
        $this->assertSame($version->id, $item->fresh()->catalogue_version_id);
        $this->assertSame(1, $batch->fresh()->imported_count);
        $this->assertSame('json', $version->import_provenance['provider_id']);
        $this->get(route('catalogue.show', $version))->assertOk();
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('round_exposures', 0);
    }

    public function test_invalid_rows_are_reviewable_and_selection_reports_each_outcome(): void
    {
        $batch = $this->stage([
            $this->question(),
            $this->question(['prompt' => 'Invalid country example', 'country' => 'Canada']),
            $this->question(['prompt' => 'Untrusted state example', 'status' => 'published', 'requires_enrichment' => false]),
        ]);
        $items = $batch->items()->get();
        $this->assertSame(['pending_review', 'invalid', 'invalid'], $items->pluck('status')->all());
        $this->get(route('catalogue.imports.show', [$batch, 'status' => 'invalid']))
            ->assertOk()->assertSee('Invalid country example');
        $this->get(route('catalogue.imports.items.show', [$batch, $items[1]]))->assertOk()->assertSee('Canada');
        $this->post(route('catalogue.imports.actions', $batch), [
            'action' => 'promote', 'item_ids' => $items->pluck('id')->all(),
        ])->assertRedirect()->assertSessionHas('status')->assertSessionHasErrors([
            'item_'.$items[1]->id, 'item_'.$items[2]->id,
        ]);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertSame('imported', $items[0]->fresh()->status);
        $this->assertSame('invalid', $items[1]->fresh()->status);
    }

    public function test_selection_cannot_cross_batches_or_exceed_the_request_limit(): void
    {
        $batch = $this->stage([$this->question()]);
        $other = $this->stage([$this->question(['prompt' => 'Different private source'])]);
        $first = $batch->items()->sole();
        $foreign = $other->items()->sole();
        $this->post(route('catalogue.imports.actions', $batch), [
            'action' => 'reject', 'item_ids' => [$first->id, $foreign->id],
        ])->assertNotFound();
        $this->assertSame('pending_review', $first->fresh()->status);
        $this->postJson(route('catalogue.imports.actions', $batch), [
            'action' => 'promote',
            'item_ids' => array_map(fn () => (string) Str::uuid7(), range(1, 51)),
        ])->assertUnprocessable()->assertJsonValidationErrors('item_ids');
        $this->post(route('catalogue.imports.actions', $batch), [
            'action' => 'reject', 'item_ids' => [$first->id],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('rejected', $first->fresh()->status);
        $this->assertSame('pending_review', $foreign->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_opentdb_is_queued_and_its_ai_requirement_cannot_be_bypassed_from_the_review_page(): void
    {
        $token = str_repeat('a', 64);
        Http::fake([
            'opentdb.com/api_token.php*' => Http::response(['response_code' => 0, 'token' => $token]),
            'opentdb.com/api.php*' => Http::response(['response_code' => 0, 'results' => [[
                'type' => 'multiple', 'difficulty' => 'easy', 'category' => rawurlencode('Science: Mathematics'),
                'question' => rawurlencode('Which shape has three sides?'),
                'correct_answer' => 'Triangle', 'incorrect_answers' => ['Circle', 'Square', 'Pentagon'],
            ]]]),
        ]);
        $response = $this->actingAs($this->author)->post(route('catalogue.imports.store-opentdb'), [
            'submission_key' => (string) Str::uuid7(), 'amount' => 1,
            'category' => 19, 'difficulty' => 'easy', 'type' => 'multiple',
            'requires_enrichment' => false, 'status' => 'approved',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $batch = CatalogueImportBatch::findOrFail(basename($response->headers->get('Location')));
        Queue::assertPushed(ProcessCatalogueImport::class, fn ($job) => $job->batchId === $batch->id);
        Http::assertNothingSent();
        $service = app(CatalogueImports::class);
        $delay = $service->processBatch($batch->id);
        $this->assertNotNull($delay);
        $this->travel($delay + 1)->seconds();
        $service->processBatch($batch->id);
        $item = $batch->items()->sole();
        $this->assertSame('pending_ai', $item->status);
        $this->assertTrue($item->requires_enrichment);
        $this->assertNull($item->candidate['country']);
        $this->assertNull($item->candidate['difficulty']);
        $page = $this->get(route('catalogue.imports.items.show', [$batch, $item]))
            ->assertOk()->assertSee('Awaiting AI review')->assertDontSee($token);
        $this->assertStringNotContainsString($token, json_encode($batch->fresh()->toArray()));
        $this->assertStringNotContainsString($token, $batch->fresh()->getRawOriginal('provider_state'));
        $this->post(route('catalogue.imports.actions', $batch), [
            'action' => 'promote', 'item_ids' => [$item->id],
            'requires_enrichment' => false, 'enrichment' => ['approved' => true], 'status' => 'pending_review',
        ])->assertSessionHasErrors('item_'.$item->id)->assertRedirect();
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertSame('pending_ai', $item->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_active_competitors_cannot_review_or_fetch_imported_answers_including_system_owners(): void
    {
        $batch = $this->stage([$this->question()]);
        $item = $batch->items()->sole();
        $event = TriviaEvent::factory()->create(['state' => 'live']);
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($this->author);
        $registration->save();

        foreach ([false, true] as $owner) {
            $this->author->forceFill(['is_system_owner' => $owner])->save();
            $this->actingAs($this->author->fresh())->get(route('catalogue.imports.show', $batch))->assertForbidden();
            $this->get(route('catalogue.imports.items.show', [$batch, $item]))->assertForbidden();
            $this->post(route('catalogue.imports.actions', $batch), [
                'action' => 'promote', 'item_ids' => [$item->id],
            ])->assertForbidden();
            $this->post(route('catalogue.imports.store-file'), [
                'provider_id' => 'json', 'submission_key' => (string) Str::uuid7(), 'file' => $this->file([$this->question()]),
            ])->assertForbidden();
            $this->post(route('catalogue.imports.store-opentdb'), [
                'submission_key' => (string) Str::uuid7(), 'amount' => 1,
            ])->assertForbidden();
            $this->get(route('catalogue.imports.index'))->assertOk()->assertDontSee($this->question()['prompt']);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_only_system_owners_configure_providers_and_disabling_blocks_new_imports(): void
    {
        $url = route('catalogue.providers.update', 'json');
        $input = ['enabled' => false, 'max_batch_size' => 10, 'max_file_kib' => 256];
        $this->actingAs($this->author)->get(route('catalogue.providers.index'))->assertForbidden();
        $this->put($url, $input)->assertForbidden();
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('catalogue.providers.index'))->assertOk();
        $this->put($url, $input)->assertSessionHasNoErrors()->assertRedirect(route('catalogue.providers.index'));
        $setting = CatalogueProviderSetting::where('provider_id', 'json')->sole();
        $this->assertFalse($setting->enabled);
        $this->assertSame(10, (int) $setting->config['max_batch_size']);
        $this->assertSame(256, (int) $setting->config['max_file_kib']);
        $this->putJson($url, ['enabled' => true, 'max_batch_size' => 1001])
            ->assertUnprocessable()->assertJsonValidationErrors('max_batch_size');
        $this->put(route('catalogue.providers.update', 'opentdb'), [
            'enabled' => true, 'max_batch_size' => 50, 'requires_enrichment' => false,
            'endpoint' => 'https://example.invalid/private', 'class' => '\\Untrusted\\Adapter',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $descriptor = app(CatalogueProviderSettings::class)->descriptors($owner)['opentdb'];
        $this->assertTrue($descriptor['requires_enrichment']);
        $this->assertArrayNotHasKey('endpoint', $descriptor['config']);
        $this->assertArrayNotHasKey('class', $descriptor['config']);
        $this->actingAs($this->author)->post(route('catalogue.imports.store-file'), [
            'provider_id' => 'json', 'submission_key' => (string) Str::uuid7(), 'file' => $this->file([$this->question()]),
        ])->assertSessionHasErrors('provider_id')->assertRedirect();
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        Http::assertNothingSent();
    }
}
