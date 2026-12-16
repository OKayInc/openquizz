<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\Providers\OpenAiReviewProvider;
use App\Domain\Questions\QuestionMedia;
use App\Jobs\ProcessCatalogueReview;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueReviewSetting;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CatalogueReviewsDomainTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/jv8AAAAASUVORK5CYII=';

    private User $author;

    private User $owner;

    private CatalogueReviews $reviews;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
        $this->owner = User::factory()->owner()->create();
        $this->reviews = app(CatalogueReviews::class);
    }

    public function test_request_intent_does_not_spend_even_with_an_enabled_provider_and_old_credentials(): void
    {
        $setting = $this->configure();
        $this->assertStringNotContainsString('sk-test-review', $setting->getRawOriginal('api_key'));
        $token = $this->token(['reviews:request']);
        $review = $this->review(token: $token);
        $this->assertSame('awaiting_provider', $review->status);
        $this->assertSame(0, CatalogueReviews::receipt($review)['attempts']);
        $this->assertTrue(CatalogueReviews::receipt($review)['processing_available']);
        $this->assertNull(CatalogueReviews::receipt($review)['result']);
        Queue::assertNothingPushed();
        $this->conflict(fn () => $this->reviews->start($this->author, $review, $token), 403);
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        Http::assertNothingSent();
        $this->reviews->start($this->author, $review);
        $this->assertSame('queued', $review->fresh()->status);
        Queue::assertPushed(ProcessCatalogueReview::class, 1);
    }

    public function test_ai_staging_requires_completed_review_and_human_acceptance_preserving_source_and_private_revision(): void
    {
        $this->configure();
        $item = $this->staged();
        $original = $item->only(['raw_payload', 'candidate', 'provenance']);
        $review = $this->review($item);
        $this->invalid(fn () => app(CatalogueImports::class)->promote($this->author, $item), 'item');
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $review->refresh();
        $this->assertSame('complete', $review->status);
        $this->assertSame([], $review->validation_errors);
        $this->assertSame('pending_ai', $item->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertStringNotContainsString('geometric shape', $review->getRawOriginal('result'));
        $this->assertNull(CatalogueReviews::receipt($review)['result']);
        $this->assertSame('Which geometric shape has exactly three sides?', $this->reviews->details($this->author, $review)['proposal']['prompt']);
        $accept = $this->acceptance($review);
        $this->invalid(fn () => $this->reviews->accept($this->author, $review, [...$accept, 'acknowledge_accuracy' => false]), 'acknowledge_accuracy');
        $version = $this->reviews->accept($this->author, $review, $accept);
        $this->assertSame('private', $version->status);
        $this->assertSame($version->id, $this->reviews->accept($this->author, $review, $accept)->id);
        $this->assertSame($version->id, app(CatalogueImports::class)->promote($this->author, $item)->id);
        $this->assertSame('imported', $item->fresh()->status);
        $this->assertSame($original, $item->fresh()->only(['raw_payload', 'candidate', 'provenance']));
        $this->assertSame('human_accepted', $version->import_provenance['ai_review']['accuracy']);
        $this->assertSame($review->id, $version->import_provenance['ai_review']['id']);
        $this->assertSame(1, $item->batch->fresh()->imported_count);
        $this->assertDatabaseCount('catalogue_versions', 1);
        Http::assertSentCount(1);
    }

    public function test_source_changes_and_newer_revisions_block_paid_processing_or_acceptance(): void
    {
        $this->configure();
        $version = $this->version();
        $review = $this->review($version);
        $version->forceFill(['tags' => 'Changed before processing'])->save();
        $this->conflict(fn () => $this->reviews->start($this->author, $review));
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        Http::assertNothingSent();
        $review = $this->review($version);
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $this->assertSame('complete', $review->fresh()->status);
        app(ManageCatalogue::class)->save($this->author, $version, [
            ...$this->question(['prompt' => 'A newer editorial revision']), 'submission_key' => (string) Str::uuid7(),
            'fingerprint' => ManageCatalogue::fingerprint($version->fresh()),
        ]);
        $this->conflict(fn () => $this->reviews->accept($this->author, $review, $this->acceptance($review)));
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_worker_rechecks_revocation_and_reuses_a_saved_response_after_access_is_restored(): void
    {
        $this->configure();
        $token = $this->token();
        $review = $this->review(token: $token);
        $this->reviews->start($this->author, $review, $token);
        app(CatalogueApiTokens::class)->revoke($this->author, $token);
        $this->reviews->process($review->id);
        $this->assertSame('paused', $review->fresh()->status);
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        Http::assertNothingSent();
        $token = $this->token();
        $this->reviews->start($this->author, $review, $token);
        Http::fake(function () use ($token) {
            app(CatalogueApiTokens::class)->revoke($this->author, $token);

            return Http::response($this->response());
        });
        $this->reviews->process($review->id);
        $this->assertSame('paused', $review->fresh()->status);
        $this->assertNotNull($review->fresh()->saved_response);
        $this->assertNull($review->fresh()->result);
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertDatabaseCount('catalogue_review_calls', 1);
        Http::assertSentCount(1);
    }

    public function test_unknown_provider_and_worker_outcomes_never_repeat_paid_calls(): void
    {
        $this->configure();
        $review = $this->review();
        Http::fake(fn () => throw new ConnectionException('sk-test-review-never-real-network private failure'));
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $this->assertSame('outcome_unknown', $review->fresh()->status);
        $this->assertStringNotContainsString('sk-test-review', $review->fresh()->error_message);
        $this->reviews->process($review->id);
        $this->conflict(fn () => $this->reviews->start($this->author, $review));
        $this->assertDatabaseCount('catalogue_review_calls', 1);
        $next = $this->review();
        $this->reviews->start($this->author, $next);
        $next->forceFill(['status' => 'running', 'attempts' => 1, 'call_started_at' => now()])->save();
        $this->reviews->process($next->id);
        $this->assertSame('outcome_unknown', $next->fresh()->status);
        $this->assertNull($next->fresh()->saved_response);
    }

    public function test_explicit_rate_limits_are_delayed_bounded_and_record_every_attempt(): void
    {
        $this->configure();
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::sequence()
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '10'])
            ->push($this->response())
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])]);
        $review = $this->review();
        $this->reviews->start($this->author, $review);
        $this->assertSame(10, $this->reviews->process($review->id));
        $this->assertGreaterThan(0, $this->reviews->process($review->id));
        Http::assertSentCount(1);
        $this->travel(11)->seconds();
        $this->reviews->process($review->id);
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertSame(2, $review->fresh()->attempts);
        $limited = $this->review();
        $this->reviews->start($this->author, $limited);
        for ($i = 0; $i < 3; $i++) {
            $this->reviews->process($limited->id);
            $this->travel(2)->seconds();
        }
        $this->assertSame('failed', $limited->fresh()->status);
        $this->reviews->process($limited->id);
        $this->assertDatabaseCount('catalogue_review_calls', 5);
        Http::assertSentCount(5);
    }

    public function test_generated_graphic_is_private_optional_and_uses_the_shared_call_allowance(): void
    {
        $this->configure(['daily_request_limit' => 2, 'author_daily_request_limit' => 2]);
        Http::fake([
            OpenAiReviewProvider::ENDPOINT => Http::response($this->response()),
            OpenAiReviewProvider::IMAGE_ENDPOINT => Http::response(['created' => 100, 'data' => [['b64_json' => self::PNG]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 40, 'total_tokens' => 50]]),
        ]);
        $review = $this->review($this->staged());
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $imageInput = ['prompt' => 'A triangle outline without answer text.', 'submission_key' => (string) Str::uuid7()];
        $this->reviews->generateGraphic($this->author, $review, $imageInput);
        $this->reviews->processGraphic($review->id);
        $review->refresh();
        $this->assertSame('complete', $review->graphic_status);
        Storage::disk(QuestionMedia::DISK)->assertExists($review->graphic_path);
        $this->assertDatabaseCount('catalogue_media', 0);
        $this->assertDatabaseCount('catalogue_review_calls', 2);
        $this->assertStringNotContainsString($review->graphic_path, json_encode(CatalogueReviews::receipt($review)));
        $this->reviews->generateGraphic($this->author, $review, $imageInput);
        $this->reviews->processGraphic($review->id);
        Http::assertSentCount(2);
        $other = $this->review();
        $this->invalid(fn () => $this->reviews->start($this->author, $other), 'review');
        $saved = $this->reviews->accept($this->author, $review, $this->acceptance($review, ['include_generated_graphic' => true]));
        $image = $saved->media()->sole();
        $this->assertNotSame($review->graphic_path, $image->path);
        $this->assertSame($review->graphic_sha256, $image->sha256);
        $this->assertSame('ai_generated', $saved->import_provenance['ai_review']['graphic']['origin']);
        $this->assertSame('private', $saved->status);
    }

    public function test_lost_delivery_and_saved_graphic_recovery_do_not_repeat_provider_calls(): void
    {
        $this->configure();
        $review = $this->review();
        $this->reviews->start($this->author, $review);
        Queue::fake();
        $this->travel(3)->minutes();
        $this->reviews->start($this->author, $review);
        Queue::assertPushed(ProcessCatalogueReview::class, 1);
        Http::fake([
            OpenAiReviewProvider::ENDPOINT => Http::response($this->response()),
            OpenAiReviewProvider::IMAGE_ENDPOINT => function () {
                CatalogueReviewSetting::query()->update(['enabled' => false]);

                return Http::response(['created' => 100, 'data' => [['b64_json' => self::PNG]]]);
            },
        ]);
        $this->reviews->process($review->id);
        $input = ['prompt' => 'A triangle.', 'submission_key' => (string) Str::uuid7()];
        $this->reviews->generateGraphic($this->author, $review, $input);
        $this->reviews->processGraphic($review->id);
        $this->assertSame('paused', $review->fresh()->graphic_status);
        $this->assertNotNull($review->fresh()->graphic_saved_response);
        $this->assertNull($review->fresh()->graphic_path);
        $this->configure();
        $this->reviews->generateGraphic($this->author, $review, $input);
        $this->reviews->processGraphic($review->id);
        $this->assertSame('complete', $review->fresh()->graphic_status);
        Http::assertSentCount(2);
    }

    public function test_uncertainty_needs_a_resolution_and_invalid_ai_output_can_be_repaired(): void
    {
        $this->configure();
        $review = $this->review($this->staged());
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response([
            'question' => $this->question(['recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 10]),
        ], false))]);
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $review->refresh();
        $this->assertSame('complete', $review->status);
        $this->assertArrayHasKey('recommended_incorrect_penalty', $review->validation_errors);
        $this->assertTrue($this->reviews->details($this->author, $review)['requires_resolution']);
        $input = $this->acceptance($review, ['recommended_incorrect_penalty' => 200]);
        $this->invalid(fn () => $this->reviews->accept($this->author, $review, $input), 'resolution_notes');
        $saved = $this->reviews->accept($this->author, $review, [...$input, 'resolution_notes' => 'Checked the definition against the classroom geometry reference.']);
        $this->assertSame(200, $saved->recommended_incorrect_penalty);
        $this->assertSame('human_accepted', $saved->import_provenance['ai_review']['accuracy']);
        $this->assertNotEmpty($saved->import_provenance['ai_review']['uncertainties']);
    }

    public function test_deleted_tokens_changed_configuration_and_cancellation_stop_queued_spending(): void
    {
        $this->configure();
        $token = $this->token();
        $review = $this->review(token: $token);
        $this->reviews->start($this->author, $review, $token);
        $token->delete();
        $this->reviews->process($review->id);
        $this->assertSame('paused', $review->fresh()->status);
        $this->assertSame('api', $review->fresh()->origin);
        $this->assertNull($review->fresh()->execution_token_id);
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        $this->reviews->start($this->author, $review);
        $this->configure(['model' => 'changed-model']);
        $this->reviews->process($review->id);
        $this->assertSame('paused', $review->fresh()->status);
        $this->conflict(fn () => $this->reviews->start($this->author, $review));
        $this->configure();
        $this->reviews->start($this->author, $review);
        $this->reviews->cancel($this->author, $review);
        $this->reviews->process($review->id);
        $this->assertSame('cancelled', $review->fresh()->status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('catalogue_review_calls', 0);
    }

    public function test_reservations_and_rolling_limits_apply_before_provider_calls(): void
    {
        $this->configure(['daily_request_limit' => 1, 'author_daily_request_limit' => 1]);
        $first = $this->review();
        $second = $this->review();
        $this->reviews->start($this->author, $first);
        $this->invalid(fn () => $this->reviews->start($this->author, $second), 'review');
        $this->reviews->cancel($this->author, $first);
        $this->reviews->start($this->author, $second);
        $this->assertSame('queued', $second->fresh()->status);
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $lease = Cache::lock('catalogue-review:'.$second->id, 90);
        $this->assertTrue($lease->get());
        $this->assertSame(5, $this->reviews->process($second->id));
        $lease->release();
        Http::assertNothingSent();
        $this->reviews->process($second->id);
        $next = $this->review();
        $this->invalid(fn () => $this->reviews->start($this->author, $next), 'review');
        $this->travel(24)->hours();
        $this->travel(1)->seconds();
        $this->reviews->start($this->author, $next);
        $this->assertSame('queued', $next->fresh()->status);
        $this->assertDatabaseCount('catalogue_review_calls', 1);
    }

    public function test_manual_submission_key_collision_cannot_relabel_or_change_an_existing_version(): void
    {
        $this->configure();
        $review = $this->review($this->staged());
        Http::fake([OpenAiReviewProvider::ENDPOINT => Http::response($this->response())]);
        $this->reviews->start($this->author, $review);
        $this->reviews->process($review->id);
        $input = $this->acceptance($review);
        $manual = app(ManageCatalogue::class)->save($this->author, null, $input);
        $manual->forceFill(['status' => 'published', 'import_provenance' => ['unchanged' => true]])->save();
        $this->conflict(fn () => $this->reviews->accept($this->author, $review, $input));
        $this->assertSame('published', $manual->fresh()->status);
        $this->assertSame(['unchanged' => true], $manual->fresh()->import_provenance);
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertSame('pending_ai', CatalogueImportItem::findOrFail($review->import_item_id)->status);
    }

    private function configure(array $overrides = []): CatalogueReviewSetting
    {
        return app(CatalogueReviewSettings::class)->update($this->owner, 'openai', array_replace([
            'enabled' => true, 'model' => 'review-fixture', 'image_model' => 'image-fixture',
            'api_key' => 'sk-test-review-never-real-network', 'web_search_enabled' => true,
            'max_output_tokens' => 4096, 'daily_request_limit' => 20,
            'author_daily_request_limit' => 10, 'max_active_requests' => 2,
        ], $overrides));
    }

    private function question(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'Which shape has three sides?', 'answer_type' => 'multiple_choice',
            'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1,
            'exact_answer' => null, 'alternative_answers' => [], 'category' => 'Geometry', 'subcategory' => null,
            'tags' => 'shapes', 'difficulty' => 'easy', 'language' => 'en', 'audience_tags' => ['Families'],
            'education_level' => 'Grade 1', 'country' => 'CA', 'geographic_relevance' => null,
            'time_limit_seconds' => 20, 'recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 200,
        ], $overrides);
    }

    private function version(): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($this->author, null, [
            ...$this->question(), 'source' => 'Original classroom question', 'licence' => 'CC0 1.0',
            'submission_key' => (string) Str::uuid7(),
        ]);
    }

    private function staged(): CatalogueImportItem
    {
        return app(CatalogueGenerations::class)->submitExternal($this->author, [$this->question()], (string) Str::uuid7())->items()->sole();
    }

    private function review(CatalogueVersion|CatalogueImportItem|null $target = null, ?CatalogueApiToken $token = null, array $input = []): CatalogueReviewRequest
    {
        $target ??= $this->version();

        return $this->reviews->request($this->author, $token, array_replace([
            'target_type' => $target instanceof CatalogueVersion ? 'catalogue_version' : 'import_item',
            'target_id' => $target->id, 'submission_key' => (string) Str::uuid7(),
        ], $input));
    }

    private function response(array $overrides = [], bool $search = true): array
    {
        $findings = [];
        foreach (CatalogueReviews::CHECKS as $check) {
            $findings[$check] = ['status' => $check === 'accuracy' ? 'supported' : 'suggestion', 'summary' => 'Review of '.$check.'.'];
        }
        $document = array_replace([
            'question' => $this->question(['prompt' => 'Which geometric shape has exactly three sides?']),
            'findings' => $findings, 'references' => [
                ['title' => 'Geometry source', 'url' => 'https://example.test/geometry', 'claim' => 'A triangle has three sides.'],
            ], 'uncertainties' => [], 'graphic_brief' => 'An original triangle diagram without answer text.',
        ], $overrides);
        $output = $search ? [['type' => 'web_search_call', 'status' => 'completed', 'id' => 'ws_fixture',
            'action' => ['type' => 'search', 'sources' => [['type' => 'url', 'url' => 'https://example.test/geometry']]]]] : [];
        $output[] = ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [[
            'type' => 'output_text', 'text' => json_encode($document),
            'annotations' => [['type' => 'url_citation', 'title' => 'Geometry source', 'url' => 'https://example.test/geometry',
                'start_index' => 0, 'end_index' => 1]],
        ]]];

        return ['id' => 'resp_review_fixture', 'model' => 'review-fixture', 'status' => 'completed', 'output' => $output,
            'usage' => ['input_tokens' => 140, 'output_tokens' => 240, 'total_tokens' => 380]];
    }

    private function acceptance(CatalogueReviewRequest $review, array $overrides = []): array
    {
        return array_replace($review->fresh()->result['question'], [
            'source_fingerprint' => $review->source_fingerprint, 'submission_key' => (string) Str::uuid7(),
            'acknowledge_accuracy' => true,
        ], $overrides);
    }

    private function token(array $scopes = ['reviews:request', 'reviews:write']): CatalogueApiToken
    {
        $issued = app(CatalogueApiTokens::class)->issue($this->author, ['name' => 'Review fixture', 'scopes' => $scopes]);

        return app(CatalogueApiTokens::class)->authenticate($issued->plainTextToken);
    }

    private function invalid(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('Expected local validation rejection.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    private function conflict(callable $operation, int $status = 409): void
    {
        try {
            $operation();
            $this->fail('Expected an authorization or state rejection.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
