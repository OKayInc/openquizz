<?php

namespace Tests\Feature;

use App\Domain\Gameplay\LiveGame;
use App\Domain\Gameplay\PlayService;
use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Jobs\ProcessCatalogueImport;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueVersion;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogueApiTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(QuestionMedia::DISK);
        Http::preventStrayRequests();
        Queue::fake();
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function headers(array $scopes = ['catalogue:read', 'catalogue:write'], ?User $actor = null, ?string $key = null): array
    {
        $actor ??= $this->author;
        sort($scopes);
        $identity = $actor->id.'|'.implode(',', $scopes);
        $this->tokens[$identity] ??= app(CatalogueApiTokens::class)->issue($actor, [
            'name' => 'Endpoint test', 'scopes' => $scopes,
        ])->plainTextToken;

        return [
            'Authorization' => 'Bearer '.$this->tokens[$identity],
            'Accept' => 'application/json',
            ...($key === null ? [] : ['Idempotency-Key' => $key]),
        ];
    }

    private function question(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'Which fictional city is used by this API fixture?',
            'answer_type' => 'text', 'exact_answer' => 'Private fixture answer',
            'source' => 'Original API fixture', 'licence' => 'CC0 1.0',
        ], $overrides);
    }

    private function version(array $overrides = [], ?User $actor = null): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($actor ?? $this->author, null, [
            ...$this->question($overrides), 'country' => $overrides['country'] ?? null,
            'submission_key' => (string) Str::uuid7(),
        ]);
    }

    private function publish(CatalogueVersion $version): void
    {
        $catalogue = app(QuestionCatalogue::class);
        $catalogue->moderate(User::findOrFail($version->item->owner_id), $version, 'submit');
        $catalogue->moderate(User::factory()->owner()->create(), $version, 'approve');
    }

    private function batch(array $rows, ?User $actor = null): CatalogueImportBatch
    {
        return app(CatalogueImports::class)->startFile($actor ?? $this->author, 'json',
            UploadedFile::fake()->createWithContent('private-source.json', json_encode(['questions' => $rows])),
            ['submission_key' => (string) Str::uuid7()],
        );
    }

    private function png(): UploadedFile
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\x00\xff\x00\x00")).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('question.png', $png);
    }

    public function test_discovery_and_catalogue_listing_use_scopes_and_safe_paginated_projections(): void
    {
        $own = $this->version(['category' => 'Own category', 'subcategory' => 'Own subcategory']);
        $other = User::factory()->create(['can_create_events' => true]);
        $private = $this->version(['prompt' => 'Another author private prompt', 'category' => 'Private category'], $other);
        $public = $this->version(['prompt' => 'Published source prompt', 'category' => 'Public category'], $other);
        $this->publish($public);
        $headers = $this->headers(['catalogue:read']);

        foreach (['capabilities', 'question-types', 'providers'] as $resource) {
            $response = $this->getJson('/api/v1/'.$resource, $headers)->assertOk()->assertJsonStructure(['data']);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertNull($response->headers->get('Set-Cookie'));
        }
        $this->getJson('/api/v1/question-types', $headers)->assertJsonFragment(['id' => 'multiple_choice']);
        $this->getJson('/api/v1/categories', $headers)->assertOk()
            ->assertJsonFragment(['name' => 'Own category'])->assertDontSee('Private category');

        $list = $this->getJson('/api/v1/catalogue/questions?scope=mine&per_page=1', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 1)
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next']]);
        foreach (['exact_answer', 'alternative_answers', 'options', 'snapshot', 'import_provenance', 'fingerprint', 'media'] as $field) {
            $this->assertArrayNotHasKey($field, $list->json('data.0'));
        }
        $list->assertDontSee($own->snapshot['exact_answer'])->assertDontSee($private->prompt);
        $this->getJson('/api/v1/catalogue/questions?scope=global', $headers)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $public->id)->assertDontSee($public->snapshot['exact_answer']);
        $this->getJson('/api/v1/catalogue/questions?per_page=101', $headers)->assertUnprocessable();
        $this->getJson('/api/v1/catalogue/questions?scope=review', $headers)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_question_detail_preserves_private_and_paid_answer_boundaries(): void
    {
        $own = $this->version();
        $other = User::factory()->create(['can_create_events' => true]);
        $public = $this->version(['prompt' => 'Public free question', 'exact_answer' => 'Public free answer'], $other);
        $paid = $this->version(['prompt' => 'Paid question preview', 'exact_answer' => 'Paid answer must remain private', 'access' => 'paid'], $other);
        $private = $this->version(['prompt' => 'Unpublished private question'], $other);
        $this->publish($public);
        $this->publish($paid);
        $headers = $this->headers(['catalogue:read']);

        $this->getJson('/api/v1/catalogue/questions/'.$own->id, $headers)->assertOk()
            ->assertJsonPath('data.exact_answer', $own->snapshot['exact_answer'])
            ->assertJsonStructure(['data' => ['fingerprint', 'media', 'prompt_image_ids', 'option_media_ids']]);
        $this->getJson('/api/v1/catalogue/questions/'.$public->id, $headers)->assertOk()
            ->assertJsonPath('data.exact_answer', $public->snapshot['exact_answer'])
            ->assertJsonMissingPath('data.fingerprint');
        $locked = $this->getJson('/api/v1/catalogue/questions/'.$paid->id, $headers)->assertOk()
            ->assertJsonPath('data.locked', true)->assertJsonMissingPath('data.exact_answer')
            ->assertJsonMissingPath('data.options')->assertJsonMissingPath('data.media');
        $locked->assertDontSee($paid->snapshot['exact_answer']);
        foreach ([$this->author, User::factory()->owner()->create()] as $outsider) {
            $this->getJson('/api/v1/catalogue/questions/'.$private->id, $this->headers(['catalogue:read'], $outsider))->assertNotFound();
        }
        $this->getJson('/api/v1/catalogue/questions/not-a-uuid', $headers)->assertNotFound();
    }

    public function test_write_only_token_creates_private_content_without_receiving_an_answer_projection(): void
    {
        $headers = $this->headers(['catalogue:write'], key: (string) Str::uuid7());
        $response = $this->postJson('/api/v1/catalogue/questions', $this->question(), $headers)
            ->assertCreated()->assertJsonPath('data.status', 'private')
            ->assertJsonStructure(['data' => ['id', 'catalogue_item_id', 'revision', 'status', 'fingerprint', 'links' => ['self']]]);
        $version = CatalogueVersion::findOrFail($response->json('data.id'));
        foreach (['prompt', 'exact_answer', 'alternative_answers', 'options', 'media', 'snapshot', 'import_provenance'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json('data'));
        }
        $this->assertSame($this->author->id, $version->item->owner_id);
        $this->assertSame('private', $version->status);
        $this->assertNull($version->country);
        $this->assertSame([], $version->audience_tags);
        $this->assertNull($version->education_level);
        $this->getJson('/api/v1/catalogue/questions/'.$version->id, $headers)->assertForbidden();
        $this->postJson('/api/v1/catalogue/questions', $this->question(), $this->headers(['catalogue:read'], key: (string) Str::uuid7()))
            ->assertForbidden();
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public function test_creation_replays_by_author_and_request_key_and_conflicts_on_different_content(): void
    {
        $key = (string) Str::uuid7();
        $fields = $this->question(['time_limit_seconds' => 30, 'language' => 'FR-ca']);
        $headers = $this->headers(key: $key);
        $first = $this->postJson('/api/v1/catalogue/questions', $fields, $headers)->assertCreated();
        $id = $first->json('data.id');
        $this->postJson('/api/v1/catalogue/questions', array_reverse($fields, true), $headers)
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/catalogue/questions', ['prompt' => 'Different request content'] + $fields, $headers)->assertConflict();
        $this->assertDatabaseCount('catalogue_versions', 1);

        $other = User::factory()->create(['can_create_events' => true]);
        $second = $this->postJson('/api/v1/catalogue/questions', $fields, $this->headers(actor: $other, key: $key))->assertCreated();
        $this->assertNotSame($id, $second->json('data.id'));
        $this->assertDatabaseCount('catalogue_versions', 2);
        $this->getJson('/api/v1/catalogue/questions/'.$id, $this->headers(['catalogue:read'], $other))->assertNotFound();
    }

    public function test_multiple_choice_and_structured_classification_round_trip_through_the_api(): void
    {
        $fields = $this->question([
            'answer_type' => 'multiple_choice', 'exact_answer' => null,
            'options' => ['First choice', 'Correct choice', 'Third choice'], 'correct_option' => 1,
            'category' => 'Science', 'subcategory' => 'Mathematics', 'difficulty' => 'easy',
            'language' => 'fr-ca', 'country' => 'CA', 'education_level' => 'Grade 6',
            'audience_tags' => ['Families', 'Secondary students'],
            'recommended_correct_points' => 10, 'recommended_incorrect_penalty' => 20,
            'time_limit_seconds' => 25,
        ]);
        $response = $this->postJson('/api/v1/catalogue/questions', $fields, $this->headers(key: (string) Str::uuid7()))
            ->assertCreated();
        $this->getJson('/api/v1/catalogue/questions/'.$response->json('data.id'), $this->headers(['catalogue:read']))
            ->assertOk()->assertJsonPath('data.options', $fields['options'])
            ->assertJsonPath('data.correct_option', 1)->assertJsonPath('data.country', 'CA')
            ->assertJsonPath('data.education_level', 'Grade 6')->assertJsonPath('data.audience_tags', $fields['audience_tags'])
            ->assertJsonPath('data.recommended_correct_points', 10)->assertJsonPath('data.recommended_incorrect_penalty', 20)
            ->assertJsonPath('data.time_limit_seconds', 25);
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    #[DataProvider('privilegedFields')]
    public function test_unknown_and_privileged_question_fields_are_rejected_without_side_effects(string $field, mixed $value): void
    {
        $this->postJson('/api/v1/catalogue/questions', $this->question([$field => $value]), $this->headers(key: (string) Str::uuid7()))
            ->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
        Http::assertNothingSent();
    }

    public static function privilegedFields(): array
    {
        return [
            'owner' => ['owner_id', '8ccd424e-81a0-43b1-89d5-c9e868126a88'],
            'publication' => ['status', 'published'],
            'reviewer' => ['reviewed_by', '8ccd424e-81a0-43b1-89d5-c9e868126a88'],
            'revision' => ['revision', 99],
            'source history' => ['import_provenance', ['requires_enrichment' => false]],
            'AI approval' => ['ai_reviewed', true],
            'raw snapshot' => ['snapshot', ['exact_answer' => 'Injected']],
            'translation link' => ['translation_of_id', '8ccd424e-81a0-43b1-89d5-c9e868126a88'],
            'unrecognized field' => ['unexpected_field', 'value'],
        ];
    }

    public function test_idempotency_header_is_required_and_cannot_conflict_with_a_body_identity(): void
    {
        $headers = $this->headers();
        $this->postJson('/api/v1/catalogue/questions', $this->question(), $headers)->assertUnprocessable();
        $this->postJson('/api/v1/catalogue/questions', $this->question(), [
            ...$headers, 'Idempotency-Key' => 'not-a-uuid',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/catalogue/questions', $this->question(['submission_key' => (string) Str::uuid7()]), [
            ...$headers, 'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_revisions_preserve_old_versions_event_copies_and_successful_retries(): void
    {
        $original = $this->version();
        $this->publish($original);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $eventCopy = app(QuestionCatalogue::class)->import($this->author, $original, $event->id);
        $headers = $this->headers();
        $fingerprint = $this->getJson('/api/v1/catalogue/questions/'.$original->id, $headers)->assertOk()->json('data.fingerprint');
        $fields = $this->question([
            'prompt' => 'A revised API question', 'exact_answer' => 'Revised answer', 'fingerprint' => $fingerprint,
        ]);
        $key = (string) Str::uuid7();
        $url = '/api/v1/catalogue/questions/'.$original->id.'/revisions';
        $created = $this->postJson($url, $fields, [...$headers, 'Idempotency-Key' => $key])->assertCreated()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.status', 'private');
        $this->postJson($url, $fields, [...$headers, 'Idempotency-Key' => $key])->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'));
        $this->postJson($url, $fields, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertConflict();
        $this->postJson('/api/v1/catalogue/questions/'.$created->json('data.id').'/revisions', [
            ...$fields, 'fingerprint' => str_repeat('0', 64),
        ], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertUnprocessable();
        $this->assertSame('published', $original->fresh()->status);
        $this->assertSame($this->question()['prompt'], $original->fresh()->prompt);
        $this->assertSame($original->id, $eventCopy->fresh()->catalogue_version_id);
        $this->assertSame($original->prompt, $eventCopy->fresh()->prompt);
        $this->assertSame($original->snapshot['exact_answer'], $eventCopy->fresh()->exact_answer);
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_multipart_media_stays_private_and_retry_does_not_duplicate_files(): void
    {
        $headers = $this->headers(key: (string) Str::uuid7());
        $first = $this->post('/api/v1/catalogue/questions', $this->question(['question_images' => [$this->png()]]), $headers)->assertCreated();
        $version = CatalogueVersion::findOrFail($first->json('data.id'));
        $this->post('/api/v1/catalogue/questions', $this->question(['question_images' => [$this->png()]]), $headers)
            ->assertOk()->assertJsonPath('data.id', $version->id);
        $details = $this->getJson('/api/v1/catalogue/questions/'.$version->id, $headers)->assertOk();
        $media = $version->media()->sole();
        $url = '/api/v1/catalogue/questions/'.$version->id.'/media/'.$media->id;
        $this->assertSame($url, parse_url($details->json('data.media.0.url'), PHP_URL_PATH));
        $this->assertArrayNotHasKey('path', $details->json('data.media.0'));
        $this->get($url, $headers)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($url)->assertUnauthorized();
        $otherVersion = $this->version(['prompt' => 'Another own version']);
        $this->get('/api/v1/catalogue/questions/'.$otherVersion->id.'/media/'.$media->id, $headers)->assertNotFound();
        $this->get($url, $this->headers(['catalogue:read'], User::factory()->owner()->create()))->assertNotFound();
        $this->assertCount(1, Storage::disk(QuestionMedia::DISK)->allFiles());
    }

    public function test_media_validation_never_fetches_urls_or_writes_an_invalid_upload(): void
    {
        foreach ([
            'https://example.invalid/image.png',
            UploadedFile::fake()->createWithContent('unsafe.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            $this->png()->size(2049),
        ] as $invalid) {
            $this->post('/api/v1/catalogue/questions', $this->question(['question_images' => [$invalid]]),
                $this->headers(key: (string) Str::uuid7()),
            )->assertUnprocessable();
        }
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
        Http::assertNothingSent();
    }

    public function test_json_imports_stage_each_row_and_only_expose_answers_with_the_read_scope(): void
    {
        $valid = $this->question();
        $rows = [
            $valid,
            $this->question(['prompt' => 'Invalid country question', 'country' => 'Canada']),
            $valid,
            $this->question(['prompt' => 'Untrusted approval question', 'status' => 'published']),
        ];
        $writeHeaders = $this->headers(['imports:write'], key: (string) Str::uuid7());
        $response = $this->postJson('/api/v1/imports', ['provider_id' => 'json', 'questions' => $rows], $writeHeaders)
            ->assertCreated()->assertJsonPath('data.status', 'complete')
            ->assertJsonPath('data.processed_count', 4)->assertJsonPath('data.valid_count', 1)
            ->assertJsonPath('data.invalid_count', 2)->assertJsonPath('data.duplicate_count', 1)
            ->assertJsonMissingPath('data.raw_payload')->assertJsonMissingPath('data.candidate')
            ->assertDontSee($valid['exact_answer'])->assertDontSee($valid['prompt']);
        $batch = CatalogueImportBatch::findOrFail($response->json('data.id'));
        $items = $batch->items()->orderBy('position')->get();
        $this->assertSame(['pending_review', 'invalid', 'duplicate', 'invalid'], $items->pluck('status')->all());
        $this->assertSame($items[0]->id, $items[2]->duplicate_of_id);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->getJson('/api/v1/imports/'.$batch->id, $writeHeaders)->assertForbidden();
        $this->getJson('/api/v1/imports/'.$batch->id.'/items/'.$items[0]->id, $writeHeaders)->assertForbidden();

        $readHeaders = $this->headers(['imports:read']);
        $this->getJson('/api/v1/imports?provider_id=json&status=complete&per_page=1', $readHeaders)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $batch->id)->assertDontSee($valid['exact_answer']);
        $this->getJson('/api/v1/imports/'.$batch->id, $readHeaders)->assertOk()
            ->assertJsonMissingPath('data.source_filename')->assertJsonMissingPath('data.provider_state')
            ->assertJsonMissingPath('data.pending_page')->assertJsonMissingPath('data.query');
        $this->getJson('/api/v1/imports/'.$batch->id.'/items?status=invalid&per_page=1', $readHeaders)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.status', 'invalid')->assertJsonMissingPath('data.0.raw_payload')
            ->assertJsonMissingPath('data.0.candidate')->assertDontSee($valid['exact_answer']);
        $this->getJson('/api/v1/imports/'.$batch->id.'/items/'.$items[0]->id, $readHeaders)->assertOk()
            ->assertJsonPath('data.raw_payload.exact_answer', $valid['exact_answer'])
            ->assertJsonPath('data.candidate.exact_answer', $valid['exact_answer'])
            ->assertJsonPath('data.candidate.country', null)->assertJsonPath('data.validation_errors', [])
            ->assertJsonMissingPath('data.provenance.source_filename')->assertJsonMissingPath('data.promotion_key');
        $this->getJson('/api/v1/imports/'.$batch->id.'/items/'.$items[1]->id, $readHeaders)->assertOk()
            ->assertJsonPath('data.raw_payload.country', 'Canada')->assertJsonStructure(['data' => ['validation_errors' => ['country']]]);
        $this->postJson('/api/v1/imports/'.$batch->id.'/items/'.$items[0]->id.'/promote', [], $readHeaders)->assertForbidden();
        $this->getJson('/api/v1/imports?per_page=101', $readHeaders)->assertUnprocessable();
        $this->getJson('/api/v1/imports/'.$batch->id.'/items?status=approved', $readHeaders)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_json_and_file_import_retries_do_not_duplicate_batches_or_change_source_content(): void
    {
        $fields = ['provider_id' => 'json', 'questions' => [$this->question()]];
        $headers = $this->headers(['imports:write'], key: (string) Str::uuid7());
        $first = $this->postJson('/api/v1/imports', $fields, $headers)->assertCreated();
        $fields['questions'][0] = array_reverse($fields['questions'][0], true);
        $this->postJson('/api/v1/imports', $fields, $headers)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $fields['questions'][0]['exact_answer'] = 'Changed source answer';
        $this->postJson('/api/v1/imports', $fields, $headers)->assertConflict();

        $csv = "prompt,answer_type,exact_answer,source,licence\nCSV question,number,3,Original fixture,CC0 1.0\n";
        $fileHeaders = $this->headers(['imports:write'], key: (string) Str::uuid7());
        $file = $this->post('/api/v1/imports', [
            'provider_id' => 'csv', 'file' => UploadedFile::fake()->createWithContent('questions.csv', $csv),
        ], $fileHeaders)->assertCreated()->assertJsonPath('data.valid_count', 1);
        $this->post('/api/v1/imports', [
            'provider_id' => 'csv', 'file' => UploadedFile::fake()->createWithContent('questions.csv', $csv),
        ], $fileHeaders)->assertOk()->assertJsonPath('data.id', $file->json('data.id'));
        $this->post('/api/v1/imports', [
            'provider_id' => 'csv', 'file' => UploadedFile::fake()->createWithContent('questions.csv', str_replace(',3,', ',4,', $csv)),
        ], $fileHeaders)->assertConflict();
        $this->assertDatabaseCount('catalogue_import_batches', 2);
        $this->assertDatabaseCount('catalogue_import_items', 2);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
        Http::assertNothingSent();
    }

    public function test_import_requests_reject_unknown_fields_missing_keys_and_unbounded_or_malformed_sources(): void
    {
        $valid = ['provider_id' => 'json', 'questions' => [$this->question()]];
        $this->postJson('/api/v1/imports', $valid, $this->headers(['imports:write']))->assertUnprocessable();
        foreach ([
            [...$valid, 'status' => 'published'],
            [...$valid, 'user_id' => (string) Str::uuid7()],
            [...$valid, 'requires_enrichment' => false],
            [...$valid, 'questions' => []],
            [...$valid, 'questions' => ['named' => $this->question()]],
            [...$valid, 'questions' => array_fill(0, 1001, $this->question())],
            ['provider_id' => 'https://example.invalid/provider', 'amount' => 1],
            ['provider_id' => 'opentdb', 'amount' => 1, 'url' => 'https://example.invalid/api'],
        ] as $fields) {
            $this->postJson('/api/v1/imports', $fields, $this->headers(['imports:write'], key: (string) Str::uuid7()))
                ->assertUnprocessable();
        }
        foreach ([
            UploadedFile::fake()->createWithContent('questions.json', '{broken-json'),
            UploadedFile::fake()->createWithContent('questions.json', json_encode(['questions' => [$this->question()]]))->size(2049),
        ] as $file) {
            $this->post('/api/v1/imports', ['provider_id' => 'json', 'file' => $file],
                $this->headers(['imports:write'], key: (string) Str::uuid7()),
            )->assertUnprocessable();
        }
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $this->assertDatabaseCount('catalogue_import_items', 0);
        $this->assertDatabaseCount('catalogue_versions', 0);
        Http::assertNothingSent();
        Queue::assertNotPushed(ProcessCatalogueImport::class);
    }

    public function test_import_actions_are_owner_scoped_and_preserve_a_single_private_revision(): void
    {
        $batch = $this->batch([
            $this->question(),
            $this->question(['prompt' => 'Question to reject']),
            $this->question(['prompt' => 'Invalid source', 'country' => 'Canada']),
        ]);
        [$first, $rejected, $invalid] = $batch->items()->orderBy('position')->get()->all();
        $otherBatch = $this->batch([$this->question(['prompt' => 'Another batch source'])]);
        $unrelated = $otherBatch->items()->sole();
        $headers = $this->headers(['imports:write']);
        $itemUrl = '/api/v1/imports/'.$batch->id.'/items/'.$first->id;
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $foreignHeaders = $this->headers(['imports:read', 'imports:write'], $outsider);
            $this->getJson('/api/v1/imports', $foreignHeaders)->assertOk()->assertJsonCount(0, 'data');
            foreach (['/api/v1/imports/'.$batch->id, $itemUrl] as $url) {
                $this->getJson($url, $foreignHeaders)->assertNotFound();
            }
            foreach ([$itemUrl.'/promote', $itemUrl.'/reject', '/api/v1/imports/'.$batch->id.'/resume'] as $url) {
                $this->postJson($url, [], $foreignHeaders)->assertNotFound();
            }
        }
        $crossBatch = '/api/v1/imports/'.$batch->id.'/items/'.$unrelated->id;
        $this->getJson($crossBatch, $this->headers(['imports:read']))->assertNotFound();
        $this->postJson($crossBatch.'/reject', [], $headers)->assertNotFound();
        $this->postJson($itemUrl.'/promote', ['candidate' => ['exact_answer' => 'Injected answer']], $headers)->assertUnprocessable();
        $this->postJson($itemUrl.'/promote', ['status' => 'published'], $headers)->assertUnprocessable();

        $promoted = $this->postJson($itemUrl.'/promote', [], $headers)->assertCreated()
            ->assertJsonPath('data.status', 'private')->assertJsonMissingPath('data.exact_answer')
            ->assertJsonMissingPath('data.prompt');
        $this->postJson($itemUrl.'/promote', [], $headers)->assertOk()->assertJsonPath('data.id', $promoted->json('data.id'));
        $this->postJson('/api/v1/imports/'.$batch->id.'/items/'.$invalid->id.'/promote', [], $headers)->assertUnprocessable();
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/v1/imports/'.$batch->id.'/items/'.$rejected->id.'/reject', [], $headers)->assertOk()
                ->assertJsonPath('data.status', 'rejected')->assertJsonMissingPath('data.candidate');
        }
        $version = CatalogueVersion::findOrFail($promoted->json('data.id'));
        $this->assertSame('private', $version->status);
        $this->assertSame($this->author->id, $version->item->owner_id);
        $this->assertSame($this->question()['exact_answer'], $version->snapshot['exact_answer']);
        $this->assertNull($version->country);
        $this->assertSame('json', $version->import_provenance['provider_id']);
        $this->assertSame($version->id, $first->fresh()->catalogue_version_id);
        $this->assertSame(1, $batch->fresh()->imported_count);
        $this->assertSame(1, $batch->fresh()->rejected_count);
        $this->assertSame('pending_review', $unrelated->fresh()->status);
        $this->assertSame('Question to reject', $rejected->fresh()->raw_payload['prompt']);
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('round_exposures', 0);
    }

    public function test_opentdb_api_imports_are_queued_and_cannot_bypass_the_ai_review_gate(): void
    {
        $providerToken = str_repeat('b', 64);
        Http::fake([
            'opentdb.com/api_token.php*' => Http::response(['response_code' => 0, 'token' => $providerToken]),
            'opentdb.com/api.php*' => Http::response(['response_code' => 0, 'results' => [[
                'type' => 'multiple', 'difficulty' => 'easy', 'category' => rawurlencode('Science: Mathematics'),
                'question' => rawurlencode('Which shape has three sides?'),
                'correct_answer' => 'Triangle', 'incorrect_answers' => ['Circle', 'Square', 'Pentagon'],
            ]]]),
        ]);
        $fields = ['provider_id' => 'opentdb', 'amount' => 1, 'category' => 19, 'difficulty' => 'easy', 'type' => 'multiple'];
        $headers = $this->headers(['imports:write'], key: (string) Str::uuid7());
        $response = $this->postJson('/api/v1/imports', $fields, $headers)->assertAccepted()
            ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.requires_enrichment', true);
        $batch = CatalogueImportBatch::findOrFail($response->json('data.id'));
        $this->postJson('/api/v1/imports', $fields, $headers)->assertAccepted()->assertJsonPath('data.id', $batch->id);
        Queue::assertPushed(ProcessCatalogueImport::class, 1);
        Http::assertNothingSent();

        $service = app(CatalogueImports::class);
        $delay = $service->processBatch($batch->id);
        $this->assertNotNull($delay);
        $this->travel($delay + 1)->seconds();
        $service->processBatch($batch->id);
        $item = $batch->items()->sole();
        $itemUrl = '/api/v1/imports/'.$batch->id.'/items/'.$item->id;
        $readHeaders = $this->headers(['imports:read']);
        $this->getJson('/api/v1/imports/'.$batch->id, $readHeaders)->assertOk()
            ->assertJsonPath('data.status', 'complete')->assertJsonMissingPath('data.provider_state')
            ->assertJsonMissingPath('data.pending_page')->assertDontSee($providerToken);
        $this->getJson($itemUrl, $readHeaders)->assertOk()->assertJsonPath('data.status', 'pending_ai')
            ->assertJsonPath('data.requires_enrichment', true)->assertJsonPath('data.candidate.country', null)
            ->assertJsonPath('data.candidate.difficulty', null)->assertJsonPath('data.provenance.source_difficulty', 'easy')
            ->assertDontSee($providerToken);
        $this->postJson($itemUrl.'/promote', ['requires_enrichment' => false, 'status' => 'approved'], $headers)->assertUnprocessable();
        $this->postJson($itemUrl.'/promote', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('item');
        $this->assertSame('pending_ai', $item->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->postJson($itemUrl.'/reject', [], $headers)->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('Triangle', $item->fresh()->raw_payload['correct_answer']);
        Http::assertSentCount(2);
    }

    public function test_provider_disable_and_resume_are_enforced_by_api_commands(): void
    {
        $settings = app(CatalogueProviderSettings::class);
        $owner = User::factory()->owner()->create();
        $settings->update($owner, 'json', ['enabled' => false, 'max_batch_size' => 100]);
        $this->postJson('/api/v1/imports', ['provider_id' => 'json', 'questions' => [$this->question()]],
            $this->headers(['imports:write'], key: (string) Str::uuid7()),
        )->assertUnprocessable()->assertJsonValidationErrors('provider_id');
        $this->assertDatabaseCount('catalogue_import_batches', 0);

        $batch = app(CatalogueImports::class)->startRemote($this->author, 'opentdb', [
            'submission_key' => (string) Str::uuid7(), 'amount' => 1,
        ]);
        $batch->forceFill(['status' => 'paused', 'error_code' => 'provider_disabled', 'error_message' => 'Provider is disabled.'])->save();
        Queue::fake();
        $settings->update($owner, 'opentdb', ['enabled' => false, 'max_batch_size' => 100]);
        $headers = $this->headers(['imports:write']);
        $url = '/api/v1/imports/'.$batch->id.'/resume';
        $this->postJson($url, [], $headers)->assertUnprocessable();
        $this->assertSame('paused', $batch->fresh()->status);
        Queue::assertNotPushed(ProcessCatalogueImport::class);
        $settings->update($owner, 'opentdb', ['enabled' => true, 'max_batch_size' => 100]);
        $this->postJson($url, [], $this->headers(['imports:read']))->assertForbidden();
        $this->postJson($url, [], $headers)->assertAccepted()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.error', null);
        $this->postJson($url, [], $headers)->assertAccepted()->assertJsonPath('data.id', $batch->id);
        Queue::assertPushed(ProcessCatalogueImport::class, 1);
        Http::assertNothingSent();
    }

    public function test_statistics_require_their_own_scope_and_return_completed_aggregate_results_only(): void
    {
        $version = $this->version(['answer_mode' => 'direct', 'time_limit_seconds' => 30]);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id, 'answer_mode' => 'direct']);
        app(QuestionCatalogue::class)->import($this->author, $version, $event->id);
        $player = User::factory()->create(['name' => 'Private competitor fixture']);
        $event->registrations()->make()->forceFill(['user_id' => $player->id, 'checked_in_at' => now()])->save();
        $event->forceFill(['state' => 'scheduled'])->save();
        $game = app(LiveGame::class);
        $game->command($this->author, $event, 'start');
        $game->command($this->author, $event, 'open');
        $round = $event->liveRounds()->where('state', 'open')->sole();
        $this->travel(2)->seconds();
        app(PlayService::class)->act($player, $event, [
            'action' => 'submit', 'round_id' => $round->id, 'request_id' => (string) Str::uuid7(),
            'answer' => $version->snapshot['exact_answer'],
        ]);
        $game->command($this->author, $event, 'close', $round->id);
        $game->command($this->author, $event, 'reveal', $round->id);
        $url = '/api/v1/catalogue/questions/'.$version->id.'/statistics';
        $headers = $this->headers(['statistics:read']);
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.statistics.appearances', 0);
        $game->command($this->author, $event, 'complete');
        $response = $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.catalogue_version_id', $version->id)
            ->assertJsonPath('data.statistics.appearances', 1)->assertJsonPath('data.statistics.exposures', 1)
            ->assertJsonPath('data.statistics.judged', 1)->assertJsonPath('data.statistics.correct', 1)
            ->assertJsonPath('data.statistics.accuracy', 100)->assertJsonStructure(['data' => ['statistics' => ['times']]]);
        foreach ([$version->snapshot['exact_answer'], $player->id, $player->name, $player->email, $event->id, $round->id] as $privateValue) {
            $response->assertDontSee($privateValue);
        }
        $this->getJson('/api/v1/catalogue/questions/'.$version->id, $headers)->assertForbidden();
        $this->getJson($url, $this->headers(['catalogue:read']))->assertForbidden();
        $outsider = User::factory()->create(['can_create_events' => true]);
        $foreignHeaders = $this->headers(['statistics:read'], $outsider);
        $this->getJson($url, $foreignHeaders)->assertNotFound();
        $this->getJson($url, $this->headers(['statistics:read'], User::factory()->owner()->create()))->assertNotFound();
        $this->publish($version);
        $this->getJson($url, $foreignHeaders)->assertOk()->assertJsonPath('data.statistics.correct', 1);
        $paid = $this->version(['prompt' => 'Paid statistics question', 'access' => 'paid']);
        $this->publish($paid);
        $this->getJson('/api/v1/catalogue/questions/'.$paid->id.'/statistics', $foreignHeaders)->assertForbidden();
    }

    public function test_global_review_submission_requires_catalogue_write_and_never_publishes_or_reviews_other_authors(): void
    {
        $version = $this->version();
        $url = '/api/v1/catalogue/questions/'.$version->id.'/submit-for-review';
        $headers = $this->headers(['catalogue:write'], key: (string) Str::uuid7());
        $this->postJson($url, [], $this->headers(['reviews:request']))->assertForbidden();
        $this->postJson($url, [], $this->headers(['catalogue:write']))->assertUnprocessable();
        $this->postJson($url, ['status' => 'published', 'action' => 'approve'], $headers)->assertUnprocessable();
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $this->postJson($url, [], $this->headers(['catalogue:write'], $outsider, (string) Str::uuid7()))->assertNotFound();
            $this->postJson('/api/v1/catalogue/questions/'.$version->id.'/revisions', $this->question([
                'fingerprint' => ManageCatalogue::fingerprint($version),
            ]), $this->headers(['catalogue:write'], $outsider, (string) Str::uuid7()))->assertNotFound();
        }
        $this->assertSame('private', $version->fresh()->status);
        $this->postJson($url, [], $headers)->assertOk()
            ->assertJsonPath('data.id', $version->id)->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.exact_answer')->assertJsonMissingPath('data.prompt');
        $this->postJson($url, [], $headers)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame('pending', $version->fresh()->status);
        $this->assertNull($version->fresh()->reviewed_by);
        $this->assertDatabaseMissing('catalogue_versions', ['status' => 'published']);
        $this->getJson('/api/v1/catalogue/questions/'.$version->id, $this->headers(['catalogue:read'], User::factory()->owner()->create()))
            ->assertNotFound();
    }

    public function test_competitors_cannot_use_any_catalogue_api_even_for_their_own_questions(): void
    {
        $scopes = ['catalogue:read', 'catalogue:write', 'imports:read', 'imports:write', 'statistics:read', 'reviews:request'];
        foreach ([$this->author, User::factory()->owner()->create()] as $actor) {
            $version = $this->version(actor: $actor);
            $batch = $this->batch([$this->question()], $actor);
            $headers = $this->headers($scopes, $actor);
            $event = TriviaEvent::factory()->create(['state' => 'live']);
            $registration = new EventRegistration;
            $registration->event()->associate($event);
            $registration->user()->associate($actor);
            $registration->save();
            foreach (['live', 'paused'] as $state) {
                $event->forceFill(['state' => $state])->save();
                foreach ([
                    '/api/v1/capabilities', '/api/v1/catalogue/questions',
                    '/api/v1/catalogue/questions/'.$version->id,
                    '/api/v1/catalogue/questions/'.$version->id.'/statistics',
                    '/api/v1/imports', '/api/v1/imports/'.$batch->id,
                ] as $url) {
                    $this->getJson($url, $headers)->assertForbidden();
                }
                $this->postJson('/api/v1/catalogue/questions', $this->question(), [
                    ...$headers, 'Idempotency-Key' => (string) Str::uuid7(),
                ])->assertForbidden();
                $this->postJson('/api/v1/imports', ['provider_id' => 'opentdb', 'amount' => 1], [
                    ...$headers, 'Idempotency-Key' => (string) Str::uuid7(),
                ])->assertForbidden();
            }
        }
        Http::assertNothingSent();
        Queue::assertNotPushed(ProcessCatalogueImport::class);
    }
}
