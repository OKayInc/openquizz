<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueProviderSetting;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CatalogueImportsDomainTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private CatalogueImports $imports;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->author = User::factory()->create(['can_create_events' => true]);
        $this->imports = app(CatalogueImports::class);
    }

    private function row(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'Which city is Canada’s capital?', 'answer_type' => 'multiple_choice',
            'options' => ['Toronto', 'Ottawa', 'Montreal'], 'correct_option' => 1,
            'category' => 'Geography', 'source' => 'Original example', 'licence' => 'CC0 1.0',
            'audience_tags' => ['Families', 'Adults'],
        ], $overrides);
    }

    private function fileBatch(array $rows, ?string $key = null, ?User $actor = null): CatalogueImportBatch
    {
        return $this->imports->startFile($actor ?? $this->author, 'json',
            UploadedFile::fake()->createWithContent('questions.json', json_encode($rows, JSON_THROW_ON_ERROR)),
            ['submission_key' => $key ?? (string) Str::uuid7()]);
    }

    private function sourceRow(string $prompt = 'Which city is Canada’s capital?'): array
    {
        return [
            'type' => 'multiple', 'difficulty' => 'easy', 'category' => rawurlencode('Geography'),
            'question' => rawurlencode($prompt), 'correct_answer' => rawurlencode('Ottawa'),
            'incorrect_answers' => array_map('rawurlencode', ['Toronto', 'Montreal', 'Vancouver']),
        ];
    }

    private function remoteBatch(int $count = 2, ?User $actor = null): CatalogueImportBatch
    {
        return $this->imports->startRemote($actor ?? $this->author, 'opentdb', [
            'submission_key' => (string) Str::uuid7(), 'amount' => $count,
        ]);
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected authorization to reject the operation.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    private function invalid(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('Expected validation to reject the operation.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    public function test_files_stage_valid_invalid_and_duplicate_rows_without_publishing_or_defaulting_country(): void
    {
        $valid = $this->row();
        $invalid = $this->row(['prompt' => 'Invalid answer options', 'options' => ['Same', 'Same']]);
        $batch = $this->fileBatch([$valid, $invalid, $valid]);
        $items = $batch->items()->get();

        $this->assertSame('complete', $batch->status);
        $this->assertSame(3, $batch->processed_count);
        $this->assertSame(1, $batch->valid_count);
        $this->assertSame(1, $batch->invalid_count);
        $this->assertSame(1, $batch->duplicate_count);
        $this->assertSame(['pending_review', 'invalid', 'duplicate'], $items->pluck('status')->all());
        $this->assertSame($valid, $items[0]->raw_payload);
        $this->assertNull($items[0]->candidate['country']);
        $this->assertSame(['Families', 'Adults'], $items[0]->candidate['audience_tags']);
        $this->assertSame($items[0]->id, $items[2]->duplicate_of_id);
        $this->assertArrayHasKey('options', $items[1]->validation_errors);
        $this->assertNull($items[1]->canonical_key);
        $this->assertArrayNotHasKey('raw_payload', $items[0]->toArray());
        $this->assertArrayNotHasKey('candidate', $items[0]->toArray());
        foreach ([$batch->id, ...$items->pluck('id')->all(), ...$items->pluck('promotion_key')->all()] as $id) {
            $this->assertTrue(Str::isUuid($id, 7));
        }
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_identical_submission_replays_and_reused_key_with_different_content_conflicts(): void
    {
        $key = (string) Str::uuid7();
        $batch = $this->fileBatch([$this->row()], $key);
        $this->assertSame($batch->id, $this->fileBatch([$this->row()], $key)->id);
        try {
            $this->fileBatch([$this->row(['prompt' => 'Different source'])], $key);
            $this->fail('A submission key may not change meaning.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        $this->assertDatabaseCount('catalogue_import_items', 1);
    }

    public function test_review_creates_one_private_revision_and_preserves_original_provenance_when_revised_or_copied(): void
    {
        $batch = $this->fileBatch([$this->row()]);
        $item = $batch->items()->sole();
        $sourceAttributes = $item->only(['raw_payload', 'source_hash', 'candidate', 'provenance', 'promotion_key']);
        $version = $this->imports->promote($this->author, $item);
        $this->assertSame($version->id, $this->imports->promote($this->author, $item)->id);
        $this->assertSame('private', $version->status);
        $this->assertNull($version->country);
        $this->assertSame(['Families', 'Adults'], $version->audience_tags);
        $this->assertSame($item->provenance, $version->import_provenance);
        $this->assertArrayNotHasKey('import_provenance', $version->toArray());
        $this->assertSame($sourceAttributes, $item->fresh()->only(array_keys($sourceAttributes)));
        $this->assertSame(1, $batch->fresh()->imported_count);

        $revised = app(ManageCatalogue::class)->save($this->author, $version, [
            ...$item->candidate, 'prompt' => 'Which city is the capital of Canada?',
            'submission_key' => (string) Str::uuid7(), 'fingerprint' => ManageCatalogue::fingerprint($version),
            'import_provenance' => ['forged' => true],
        ]);
        $copy = app(ManageCatalogue::class)->duplicate($this->author, $revised, (string) Str::uuid7());
        $this->assertSame($version->import_provenance, $revised->import_provenance);
        $this->assertSame($version->import_provenance, $copy->import_provenance);
        $this->assertSame($sourceAttributes, $item->fresh()->only(array_keys($sourceAttributes)));
        $this->assertDatabaseCount('catalogue_items', 2);
        $this->assertDatabaseCount('catalogue_versions', 3);
    }

    public function test_source_duplicates_are_owner_scoped_and_preserve_case_and_punctuation(): void
    {
        $original = $this->fileBatch([$this->row()])->items()->sole();
        $duplicate = $this->fileBatch([$this->row()])->items()->sole();
        $other = $this->fileBatch([$this->row()], actor: User::factory()->owner()->create())->items()->sole();
        $changed = $this->fileBatch([$this->row(['prompt' => 'which city is Canada’s capital!'])])->items()->sole();
        $this->assertSame('duplicate', $duplicate->status);
        $this->assertSame($original->id, $duplicate->duplicate_of_id);
        $this->assertSame('pending_review', $other->status);
        $this->assertNull($other->duplicate_of_id);
        $this->assertSame('pending_review', $changed->status);
        $this->assertNotSame($original->source_hash, $changed->source_hash);
    }

    public function test_remote_submission_identity_normalizes_form_numbers_and_empty_filters(): void
    {
        $key = (string) Str::uuid7();
        $batch = $this->imports->startRemote($this->author, 'opentdb', [
            'submission_key' => $key, 'amount' => 2, 'category' => 22,
        ]);
        $retry = $this->imports->startRemote($this->author, 'opentdb', [
            'submission_key' => $key, 'amount' => '2', 'category' => '22', 'type' => '', 'difficulty' => null,
        ]);
        $this->assertSame($batch->id, $retry->id);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        Http::assertNothingSent();
    }

    public function test_event_question_catalogue_saves_preserve_linked_or_previous_import_provenance(): void
    {
        $source = $this->fileBatch([$this->row()])->items()->sole();
        $version = $this->imports->promote($this->author, $source);
        $catalogue = app(QuestionCatalogue::class);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $question = $catalogue->import($this->author, $version, $event->id)->fresh()->load(['category', 'images', 'options']);
        $data = [
            'fingerprint' => CatalogueSnapshot::fingerprint($question), 'access' => 'free',
            'source' => 'Original example', 'licence' => 'CC0 1.0',
        ];
        $copy = $catalogue->save($this->author, $event, $question->id, $data);
        $this->assertSame($version->import_provenance, $copy->import_provenance);
        $revised = $catalogue->save($this->author, $event, $question->id, [
            ...$data, 'previous_id' => $version->id,
            'fingerprint' => CatalogueSnapshot::fingerprint($question->fresh()->load(['category', 'images', 'options'])),
        ]);
        $this->assertSame($version->import_provenance, $revised->import_provenance);
        $this->assertSame($version->import_provenance, $version->fresh()->import_provenance);
    }

    public function test_invalid_metadata_and_rejected_rows_do_not_block_a_corrected_reimport(): void
    {
        $invalid = $this->fileBatch([$this->row(['country' => 'ZZ'])])->items()->sole();
        $corrected = $this->fileBatch([$this->row(['country' => 'CA'])])->items()->sole();
        $this->assertSame('invalid', $invalid->status);
        $this->assertNull($invalid->canonical_key);
        $this->assertSame($invalid->source_hash, $corrected->source_hash);
        $this->assertSame('pending_review', $corrected->status);
        $duplicate = $this->fileBatch([$this->row(['country' => 'CA'])])->items()->sole();
        $this->imports->reject($this->author, $corrected);
        $this->imports->reject($this->author, $corrected);
        $this->assertNull($corrected->fresh()->canonical_key);
        $this->assertSame($corrected->id, $duplicate->fresh()->duplicate_of_id);
        $new = $this->fileBatch([$this->row(['country' => 'CA'])])->items()->sole();
        $this->assertSame('pending_review', $new->status);
        $this->assertSame(1, $corrected->batch->fresh()->rejected_count);
        $this->invalid(fn () => $this->imports->promote($this->author, $corrected), 'item');
    }

    public function test_batch_review_is_private_even_from_system_owners_and_uses_fresh_author_permissions(): void
    {
        $batch = $this->fileBatch([$this->row()]);
        $owner = User::factory()->owner()->create();
        $this->assertSame(0, $this->imports->query($owner)->count());
        try {
            $this->imports->find($owner, $batch->id);
            $this->fail('A system owner cannot inspect another author’s raw import.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        try {
            $this->imports->promote($owner, $batch->items()->sole());
            $this->fail('A system owner cannot promote another author’s private row.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('catalogue_versions', 0);
        }
        User::query()->whereKey($this->author->id)->update(['can_create_events' => false]);
        $this->forbidden(fn () => $this->imports->find($this->author, $batch->id));
        $this->forbidden(fn () => $this->imports->promote($this->author, $batch->items()->sole()));
    }

    public function test_active_competitor_can_list_owned_batches_but_not_fetch_preview_or_promote_sources(): void
    {
        $batch = $this->fileBatch([$this->row()]);
        $event = TriviaEvent::factory()->create(['state' => EventState::Live]);
        $event->registrations()->make()->forceFill(['user_id' => $this->author->id])->save();
        $this->assertSame(1, $this->imports->query($this->author)->count());
        $this->forbidden(fn () => $this->imports->find($this->author, $batch->id));
        $this->forbidden(fn () => $this->fileBatch([$this->row()]));
        $this->forbidden(fn () => $this->remoteBatch());
        $this->forbidden(fn () => $this->imports->promote($this->author, $batch->items()->sole()));
        Http::assertNothingSent();
    }

    public function test_provider_configuration_is_owner_only_and_disabled_providers_block_new_and_promoted_rows(): void
    {
        $batch = $this->fileBatch([$this->row()]);
        $settings = app(CatalogueProviderSettings::class);
        $this->forbidden(fn () => $settings->update($this->author, 'json', ['enabled' => false, 'max_batch_size' => 10]));
        $owner = User::factory()->owner()->create();
        $setting = $settings->update($owner, 'json', ['enabled' => false, 'max_batch_size' => 10]);
        $this->assertTrue(Str::isUuid($setting->id, 7));
        $this->invalid(fn () => $this->fileBatch([$this->row()]), 'provider_id');
        $this->invalid(fn () => $this->imports->promote($this->author, $batch->items()->sole()), 'provider_id');
        $settings->update($owner, 'json', ['enabled' => true, 'max_batch_size' => 1]);
        $this->invalid(fn () => $this->fileBatch([$this->row(), $this->row(['prompt' => 'Second question'])]), 'file');
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public function test_remote_pages_persist_state_and_source_rows_but_cannot_be_promoted_without_future_ai_review(): void
    {
        Http::fake([
            'opentdb.com/api_token.php*' => Http::response(['response_code' => 0, 'token' => str_repeat('a', 64)]),
            'opentdb.com/api.php*' => Http::sequence()
                ->push(['response_code' => 0, 'results' => [$this->sourceRow()]])
                ->push(['response_code' => 0, 'results' => [$this->sourceRow('What is the capital city of Canada?')]]),
        ]);
        $batch = $this->remoteBatch();
        $delay = $this->imports->processBatch($batch->id);
        $this->assertGreaterThan(0, $delay);
        $this->assertSame('waiting', $batch->fresh()->status);
        $stored = DB::table('catalogue_import_batches')->where('id', $batch->id)->value('provider_state');
        $this->assertStringNotContainsString(str_repeat('a', 64), $stored);
        $this->assertArrayNotHasKey('provider_state', $batch->fresh()->toArray());
        $this->travel($delay + 1)->seconds();
        $delay = $this->imports->processBatch($batch->id);
        $this->assertSame(1, $batch->fresh()->processed_count);
        $this->travel($delay + 1)->seconds();
        $this->assertNull($this->imports->processBatch($batch->id));
        $batch = $batch->fresh();
        $this->assertSame('complete', $batch->status);
        $this->assertSame(2, $batch->processed_count);
        $this->assertTrue($batch->requires_enrichment);
        foreach ($batch->items as $item) {
            $this->assertSame('pending_ai', $item->status);
            $this->assertTrue($item->requires_enrichment);
            $this->assertNull($item->enrichment);
            $this->assertNull($item->candidate['country']);
            $this->assertNull($item->candidate['difficulty']);
            $this->invalid(fn () => $this->imports->promote($this->author, $item), 'item');
        }
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertDatabaseCount('catalogue_versions', 0);
        Http::assertSentCount(3);
    }

    public function test_a_durable_unstaged_page_replays_without_refetching_or_duplicating_rows(): void
    {
        $batch = $this->remoteBatch(1);
        $batch->pending_page = [
            'rows' => [$this->sourceRow()], 'state' => ['token' => str_repeat('b', 64)],
            'delay' => 6, 'exhausted' => false, 'error_code' => null, 'error_message' => null,
        ];
        $batch->save();
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertSame('complete', $batch->fresh()->status);
        $this->assertNull($batch->fresh()->pending_page);
        $this->assertSame('pending_ai', $batch->items()->sole()->status);
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertDatabaseCount('catalogue_import_items', 1);
        Http::assertNothingSent();
    }

    public function test_a_queued_import_rechecks_provider_and_author_before_any_external_request(): void
    {
        $batch = $this->remoteBatch();
        $owner = User::factory()->owner()->create();
        app(CatalogueProviderSettings::class)->update($owner, 'opentdb', ['enabled' => false, 'max_batch_size' => 500]);
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertSame('paused', $batch->fresh()->status);
        $this->assertSame(0, $batch->fresh()->processed_count);
        $this->invalid(fn () => $this->imports->resume($this->author, $batch), 'provider_id');
        app(CatalogueProviderSettings::class)->update($owner, 'opentdb', ['enabled' => true, 'max_batch_size' => 500]);
        $this->imports->resume($this->author, $batch);
        User::query()->whereKey($this->author->id)->update(['email_verified_at' => null]);
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertSame('paused', $batch->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_provider_disabled_during_fetch_keeps_its_consumed_page_for_authorized_resume(): void
    {
        $batch = $this->remoteBatch(1);
        $batch->provider_state = ['token' => str_repeat('c', 64)];
        $batch->save();
        $owner = User::factory()->owner()->create();
        $settings = app(CatalogueProviderSettings::class);
        Http::fake(function () use ($owner, $settings) {
            $settings->update($owner, 'opentdb', ['enabled' => false, 'max_batch_size' => 500]);

            return Http::response(['response_code' => 0, 'results' => [$this->sourceRow()]]);
        });
        $this->assertNull($this->imports->processBatch($batch->id));
        $batch = $batch->fresh();
        $this->assertSame('paused', $batch->status);
        $this->assertSame(0, $batch->processed_count);
        $this->assertSame([$this->sourceRow()], $batch->pending_page['rows']);
        $this->assertDatabaseCount('catalogue_import_items', 0);

        $settings->update($owner, 'opentdb', ['enabled' => true, 'max_batch_size' => 500]);
        $this->imports->resume($this->author, $batch);
        $this->assertNull($this->imports->processBatch($batch->id));
        $this->assertSame('complete', $batch->fresh()->status);
        $this->assertSame('pending_ai', $batch->items()->sole()->status);
        Http::assertSentCount(1);
    }

    public function test_rate_limit_waits_do_not_erase_upstream_failure_counts_or_the_last_error(): void
    {
        $batch = $this->remoteBatch(1);
        $batch->provider_state = ['token' => str_repeat('d', 64)];
        $batch->save();
        Http::fake(['opentdb.com/api.php*' => Http::response('Unavailable', 503)]);
        for ($failure = 1; $failure <= 5; $failure++) {
            $this->travel(31)->seconds();
            $delay = $this->imports->processBatch($batch->id);
            $batch = $batch->fresh();
            $this->assertSame($failure, $batch->consecutive_failures);
            $this->assertSame('source_http_error', $batch->error_code);
            if ($failure === 5) {
                $this->assertNull($delay);
                $this->assertSame('paused', $batch->status);

                continue;
            }
            // This is the durable page produced when another worker holds the
            // shared request slot: no HTTP attempt, rows, or token advancement.
            $batch->pending_page = [
                'rows' => [], 'state' => $batch->provider_state, 'delay' => 6,
                'exhausted' => false, 'error_code' => null, 'error_message' => null,
            ];
            $batch->next_attempt_at = null;
            $batch->save();
            $this->assertSame(6, $this->imports->processBatch($batch->id));
            $this->assertSame($failure, $batch->fresh()->consecutive_failures);
            $this->assertSame('source_http_error', $batch->fresh()->error_code);
        }
        $this->assertDatabaseCount('catalogue_import_items', 0);
        Http::assertSentCount(5);
    }

    public function test_source_history_cascades_with_the_owner_without_disabling_deployment_providers(): void
    {
        $batch = $this->fileBatch([$this->row(), $this->row()]);
        $version = $this->imports->promote($this->author, $batch->items()->firstOrFail());
        // Existing catalogue ownership intentionally restricts direct account
        // deletion. The purge flow removes catalogue items before the user.
        $version->item->delete();
        $this->assertNull($batch->items()->firstOrFail()->catalogue_version_id);
        $this->author->delete();
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $this->assertDatabaseCount('catalogue_import_items', 0);
        $this->assertDatabaseMissing('catalogue_versions', ['id' => $version->id]);
        $this->assertSame(1, CatalogueProviderSetting::query()->where('provider_id', 'json')->count());
    }
}
