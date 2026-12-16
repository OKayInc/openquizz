<?php

namespace Tests\Feature;

use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Jobs\ProcessCatalogueReview;
use App\Jobs\ProcessCatalogueReviewGraphic;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueReviewSetting;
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
use Tests\TestCase;

class CatalogueReviewsHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function question(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'How many sides does a triangle have?', 'answer_type' => 'number', 'exact_answer' => '3',
            'source' => 'Original classroom question', 'licence' => 'CC0 1.0', 'category' => 'Geometry',
            'education_level' => 'Grade 3', 'audience_tags' => ['Families'], 'country' => 'CA',
            'time_limit_seconds' => 20, 'recommended_correct_points' => 10, 'recommended_incorrect_penalty' => 20,
        ], $overrides);
    }

    private function version(array $overrides = []): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($this->author, null, [
            ...$this->question($overrides), 'submission_key' => (string) Str::uuid7(),
        ])->load('media');
    }

    private function review(?CatalogueVersion $version = null): CatalogueReviewRequest
    {
        $version ??= $this->version();

        return app(CatalogueReviews::class)->request($this->author, null, [
            'provider_id' => 'openai', 'target_type' => 'catalogue_version', 'target_id' => $version->id,
            'checks' => CatalogueReviews::CHECKS, 'submission_key' => (string) Str::uuid7(),
        ]);
    }

    private function complete(CatalogueReviewRequest $review, array $question = [], array $result = []): CatalogueReviewRequest
    {
        $findings = [];
        foreach ($review->requested_checks as $check) {
            $findings[$check] = ['status' => 'suggestion', 'summary' => 'Inspect this proposed improvement.'];
        }
        $review->forceFill([
            'status' => 'complete', 'completed_at' => now(), 'validation_errors' => [],
            'result' => array_replace([
                'question' => array_replace($review->source_snapshot, $question), 'findings' => $findings,
                'evidence' => [], 'uncertainties' => [], 'graphic_brief' => 'Outline of a triangle without answer labels.',
                'model' => 'review-fixture', 'response_id' => 'fixture-response', 'usage' => [],
            ], $result),
        ])->save();

        return $review->refresh();
    }

    private function acceptance(CatalogueReviewRequest $review, array $overrides = []): array
    {
        return array_replace($review->result['question'], [
            'source_fingerprint' => $review->source_fingerprint,
            'submission_key' => (string) Str::uuid7(), 'acknowledge_accuracy' => '1',
        ], $overrides);
    }

    private function configure(): void
    {
        app(CatalogueReviewSettings::class)->update(User::factory()->owner()->create(), 'openai', [
            'enabled' => true, 'model' => 'review-fixture', 'image_model' => 'image-fixture',
            'api_key' => 'sk-fixture-review-key-never-real', 'web_search_enabled' => false,
            'daily_request_limit' => 20, 'author_daily_request_limit' => 20, 'max_active_requests' => 5,
        ]);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    }

    private function graphic(CatalogueReviewRequest $review): void
    {
        $path = $review->id.'.png';
        Storage::disk(QuestionMedia::DISK)->put($path, $this->png());
        $review->forceFill([
            'graphic_status' => 'complete', 'graphic_path' => $path, 'graphic_mime' => 'image/png',
            'graphic_sha256' => hash('sha256', $this->png()), 'graphic_size_bytes' => strlen($this->png()),
        ])->save();
    }

    public function test_verified_authors_record_intent_without_spending_and_explicitly_start_once(): void
    {
        $version = $this->version();
        $url = route('catalogue.reviews.create', ['target_type' => 'catalogue_version', 'target_id' => $version->id]);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->unverified()->create(['can_create_events' => true]))
            ->get($url)->assertRedirect(route('verification.notice'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->get(route('catalogue.reviews.index'))->assertForbidden();
        $this->actingAs($this->author)->get($url)->assertOk()->assertSee('Accuracy and answers')
            ->assertSee('Supporting factual material')->assertSee('does not call the AI provider');
        $this->get(route('catalogue.reviews.create'))->assertOk()->assertSee('Choose a question to review');
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('Request AI review');
        $this->configure();
        $input = ['target_type' => 'catalogue_version', 'target_id' => $version->id, 'provider_id' => 'openai',
            'checks' => CatalogueReviews::CHECKS, 'reference_text' => 'A triangle has three sides.',
            'submission_key' => (string) Str::uuid7(), 'status' => 'complete', 'result' => ['approved' => true],
            'user_id' => (string) Str::uuid7()];
        $this->post(route('catalogue.reviews.store'), $input)->assertSessionHasNoErrors()->assertRedirect();
        $review = CatalogueReviewRequest::query()->sole();
        $this->post(route('catalogue.reviews.store'), $input)->assertSessionHasNoErrors()
            ->assertRedirect(route('catalogue.reviews.show', $review->id));
        $this->assertSame('awaiting_provider', $review->status);
        $this->assertSame($this->author->id, $review->user_id);
        $this->assertNull($review->result);
        Queue::assertNothingPushed();
        $this->get(route('catalogue.reviews.show', $review->id))->assertOk()->assertSee('Start AI review')->assertSee('API charges');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post(route('catalogue.reviews.start', $review->id))->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertSame('queued', $review->fresh()->status);
        Queue::assertPushed(ProcessCatalogueReview::class, 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        Http::assertNothingSent();
    }

    public function test_review_settings_are_owner_only_and_never_flash_or_render_credentials(): void
    {
        $url = route('catalogue.review-providers.update', 'openai');
        $input = ['provider_id' => 'openai', 'enabled' => '1', 'model' => 'review-fixture',
            'image_model' => 'image-fixture', 'web_search_enabled' => '1',
            'api_key' => 'sk-fixture-private-review-key-never-real', 'max_output_tokens' => 4096];
        $this->actingAs($this->author)->get(route('catalogue.review-providers.index'))->assertForbidden();
        $this->put($url, $input)->assertForbidden();
        $this->actingAs(User::factory()->owner()->create())->get(route('catalogue.review-providers.index'))
            ->assertOk()->assertSee('Enable AI review')->assertSee('Image model identifier')
            ->assertSee('Allow web source lookup')->assertSee('Disabled');
        $this->assertDatabaseCount('catalogue_review_settings', 0);
        $this->from(route('catalogue.review-providers.index'))->put($url, array_replace($input, ['max_output_tokens' => 1]))
            ->assertRedirect()->assertSessionHasErrors('max_output_tokens')->assertSessionMissing('_old_input.api_key');
        $this->get(route('catalogue.review-providers.index'))->assertOk()->assertDontSee($input['api_key']);
        $this->put($url, $input)->assertRedirect(route('catalogue.review-providers.index'))->assertSessionHasNoErrors();
        $setting = CatalogueReviewSetting::query()->sole();
        $this->assertSame($input['api_key'], $setting->api_key);
        $this->assertStringNotContainsString($input['api_key'], $setting->getRawOriginal('api_key'));
        $this->get(route('catalogue.review-providers.index'))->assertOk()->assertSee('Configured')
            ->assertDontSee($input['api_key'])->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertDatabaseCount('catalogue_ai_settings', 0);
        $this->assertDatabaseCount('catalogue_provider_settings', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_results_distinguish_source_proposal_and_evidence_and_escape_untrusted_text(): void
    {
        $review = $this->complete($this->review(), ['prompt' => 'How many straight sides does a triangle have?'], [
            'findings' => ['wording' => ['status' => 'suggestion', 'summary' => '<img src=x onerror=alert(1)> Clarify the wording.']],
            'evidence' => [
                ['title' => 'Geometry reference', 'url' => 'https://example.org/geometry', 'claim' => 'A triangle has three sides.', 'kind' => 'web_search', 'retrieved' => true],
                ['title' => 'Unverified claim', 'url' => 'javascript:alert(2)', 'claim' => 'Needs confirmation.', 'kind' => 'unverified_suggestion', 'retrieved' => false],
            ],
        ]);
        $page = $this->actingAs($this->author)->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('Original question')->assertSee('AI proposal')->assertSee('How many straight sides')
            ->assertSee('Retrieved source')->assertSee('Suggested reference — not retrieved')
            ->assertSee('A triangle has three sides.')->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertDontSee('href="javascript:', false)->assertSee('rel="noopener noreferrer"', false)
            ->assertSee('Review, edit and accept')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $form = $this->get(route('catalogue.reviews.edit', $review->id))->assertOk()
            ->assertSee('name="education_level" class="form-select"', false)
            ->assertSee('name="country" class="form-select"', false)->assertSee('data-audience-tags', false)
            ->assertSee('Grade 3')->assertSee('Families')->assertSee('name="acknowledge_accuracy"', false)
            ->assertSee('name="source_fingerprint"', false);
        $this->assertMatchesRegularExpression('/<option value="CA"\s+selected>Canada<\/option>/', $form->getContent());
        Http::assertNothingSent();
    }

    public function test_acceptance_requires_human_acknowledgment_and_resolution_then_saves_a_private_revision(): void
    {
        $original = $this->version();
        $review = $this->complete($this->review($original), ['prompt' => 'How many straight sides does a triangle have?'], [
            'uncertainties' => ['Confirm that the wording excludes curved shapes.'],
        ]);
        $url = route('catalogue.reviews.accept', $review->id);
        $input = $this->acceptance($review);
        $this->actingAs($this->author)->from(route('catalogue.reviews.edit', $review->id))
            ->post($url, array_diff_key($input, ['acknowledge_accuracy' => true]))
            ->assertRedirect()->assertSessionHasErrors('acknowledge_accuracy');
        $this->post($url, $input)->assertRedirect()->assertSessionHasErrors('resolution_notes');
        $this->assertDatabaseCount('catalogue_versions', 1);
        $input['resolution_notes'] = 'Checked an elementary geometry reference and clarified that the sides are straight.';
        $response = $this->post($url, $input)->assertSessionHasNoErrors()->assertRedirect();
        $accepted = CatalogueVersion::query()->where('revision', 2)->sole();
        $response->assertRedirect(route('catalogue.show', $accepted));
        $this->assertSame('private', $accepted->status);
        $this->assertSame($original->catalogue_item_id, $accepted->catalogue_item_id);
        $this->assertSame('How many sides does a triangle have?', $original->fresh()->prompt);
        $this->assertSame('How many straight sides does a triangle have?', $accepted->prompt);
        $this->assertSame('accepted', $review->fresh()->status);
        $this->post($url, $input)->assertSessionHasNoErrors()->assertRedirect(route('catalogue.show', $accepted));
        $this->assertDatabaseCount('catalogue_versions', 2);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('round_exposures', 0);
        Http::assertNothingSent();
    }

    public function test_metadata_only_acceptance_keeps_prompt_and_answer_images_with_independent_files(): void
    {
        $version = $this->version([
            'answer_type' => 'multiple_choice', 'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1,
            'question_images' => [UploadedFile::fake()->createWithContent('prompt.png', $this->png())],
            'option_images' => [1 => UploadedFile::fake()->createWithContent('answer.png', $this->png())],
        ]);
        $review = $this->complete($this->review($version), ['category' => 'Shapes', 'time_limit_seconds' => 25]);
        $this->actingAs($this->author)->get(route('catalogue.reviews.edit', $review->id))->assertOk()
            ->assertSee($version->media->firstWhere('kind', 'prompt')->id)
            ->assertSee($version->media->firstWhere('kind', 'option')->id);
        $this->post(route('catalogue.reviews.accept', $review->id), $this->acceptance($review))
            ->assertRedirect()->assertSessionHasNoErrors();
        $accepted = CatalogueVersion::query()->where('revision', 2)->sole()->load('media');
        $this->assertCount(2, $accepted->media);
        $this->assertSame([], array_intersect($version->media->pluck('path')->all(), $accepted->media->pluck('path')->all()));
        foreach ($version->media->concat($accepted->media) as $media) {
            Storage::disk(QuestionMedia::DISK)->assertExists($media->path);
        }
        $this->assertSame(2, $accepted->media->firstWhere('kind', 'option')->position);
        $this->assertSame('Shapes', $accepted->category);
        Http::assertNothingSent();
    }

    public function test_a_source_change_blocks_accepting_a_stale_review_form(): void
    {
        $version = $this->version();
        $review = $this->complete($this->review($version));
        $this->actingAs($this->author)->get(route('catalogue.reviews.edit', $review->id))->assertOk();
        $version->forceFill(['category' => 'Changed while the review was open'])->save();
        $this->post(route('catalogue.reviews.accept', $review->id), $this->acceptance($review))->assertConflict();
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 1);
        Http::assertNothingSent();
    }

    public function test_generated_images_are_private_and_only_attached_when_selected(): void
    {
        foreach ([false, true] as $include) {
            $review = $this->complete($this->review());
            $this->graphic($review);
            $url = route('catalogue.reviews.graphic', $review->id);
            $this->actingAs($this->author)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->get(route('catalogue.reviews.edit', $review->id))->assertOk()
                ->assertSee('name="include_generated_graphic"', false)->assertSee('Attach this illustration');
            $this->actingAs(User::factory()->owner()->create())->get($url)->assertNotFound();
            $this->actingAs($this->author)->post(route('catalogue.reviews.accept', $review->id),
                $this->acceptance($review, ['include_generated_graphic' => $include ? '1' : '0']))
                ->assertRedirect()->assertSessionHasNoErrors();
            $accepted = CatalogueVersion::findOrFail($review->fresh()->accepted_version_id)->load('media');
            $this->assertCount($include ? 1 : 0, $accepted->media);
            if ($include) {
                $this->assertNotSame($review->graphic_path, $accepted->media->sole()->path);
                Storage::disk(QuestionMedia::DISK)->assertExists($accepted->media->sole()->path);
            }
        }
        Http::assertNothingSent();
    }

    public function test_review_content_and_mutations_are_owner_scoped_even_for_system_owners(): void
    {
        $review = $this->complete($this->review(), ['exact_answer' => 'Private draft answer']);
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $this->actingAs($outsider)->get(route('catalogue.reviews.index'))->assertOk()->assertDontSee('Private draft answer');
            foreach (['show', 'edit', 'graphic'] as $action) {
                $this->get(route('catalogue.reviews.'.$action, $review->id))->assertNotFound();
            }
            foreach (['start', 'cancel', 'reject', 'generate-graphic', 'accept'] as $action) {
                $this->post(route('catalogue.reviews.'.$action, $review->id), $this->acceptance($review))->assertNotFound();
            }
            $this->get(route('catalogue.reviews.create', [
                'target_type' => 'catalogue_version', 'target_id' => $review->catalogue_version_id,
            ]))->assertNotFound();
        }
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertDatabaseCount('catalogue_versions', 1);
        Http::assertNothingSent();
    }

    public function test_active_competitors_cannot_apply_reviews_and_unknown_calls_are_not_retried(): void
    {
        $this->configure();
        $review = $this->review();
        $review->forceFill(['status' => 'outcome_unknown'])->save();
        $this->actingAs($this->author)->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('not be retried automatically')
            ->assertDontSee('action="'.route('catalogue.reviews.start', $review->id).'"', false);
        $this->post(route('catalogue.reviews.start', $review->id))->assertConflict();
        $this->complete($review);
        $event = TriviaEvent::factory()->create(['state' => 'live']);
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($this->author);
        $registration->save();
        foreach ([false, true] as $owner) {
            $this->author->forceFill(['is_system_owner' => $owner])->save();
            $this->actingAs($this->author->fresh())->get(route('catalogue.reviews.index'))->assertForbidden();
            $this->get(route('catalogue.reviews.show', $review->id))->assertForbidden();
            $this->get(route('catalogue.reviews.edit', $review->id))->assertForbidden();
            $this->post(route('catalogue.reviews.accept', $review->id), $this->acceptance($review))->assertForbidden();
            $this->post(route('catalogue.reviews.reject', $review->id))->assertForbidden();
        }
        $this->assertDatabaseCount('catalogue_versions', 1);
        Http::assertNothingSent();
    }

    public function test_external_ai_drafts_enter_catalogue_after_review_and_human_acceptance(): void
    {
        $batch = app(CatalogueGenerations::class)->submitExternal($this->author, [$this->question()], (string) Str::uuid7());
        $item = $batch->items()->sole();
        $this->assertSame('pending_ai', $item->status);
        $this->actingAs($this->author)->get(route('catalogue.imports.items.show', [$batch, $item]))
            ->assertOk()->assertSee('Request AI review');
        $this->post(route('catalogue.reviews.store'), [
            'target_type' => 'import_item', 'target_id' => $item->id, 'provider_id' => 'openai',
            'checks' => CatalogueReviews::CHECKS, 'submission_key' => (string) Str::uuid7(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $review = $this->complete(CatalogueReviewRequest::query()->sole(), ['prompt' => 'How many straight sides does a triangle have?']);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->post(route('catalogue.reviews.accept', $review->id), $this->acceptance($review))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('imported', $item->fresh()->status);
        $this->assertSame(1, $batch->fresh()->imported_count);
        $this->assertSame('private', CatalogueVersion::query()->sole()->status);
        $this->assertDatabaseCount('trivia_questions', 0);
        Http::assertNothingSent();
    }

    public function test_graphic_recovery_reuses_the_original_request_and_reading_never_dispatches_work(): void
    {
        $this->configure();
        $review = $this->complete($this->review());
        $input = ['prompt' => 'Draw the outline of one triangle.', 'submission_key' => (string) Str::uuid7()];
        $url = route('catalogue.reviews.generate-graphic', $review->id);
        $this->actingAs($this->author)->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        Queue::assertPushed(ProcessCatalogueReviewGraphic::class, 1);
        $review->refresh()->forceFill(['updated_at' => now()->subMinutes(3)])->save();
        $this->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('Resume illustration processing')
            ->assertSee('name="submission_key" value="'.$input['submission_key'].'"', false)
            ->assertSee('name="prompt" value="'.$input['prompt'].'"', false);
        Queue::assertPushed(ProcessCatalogueReviewGraphic::class, 1);
        $this->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        Queue::assertPushed(ProcessCatalogueReviewGraphic::class, 2);
        $this->assertSame($input['submission_key'], $review->fresh()->graphic_submission_key);
        $review->refresh()->forceFill(['graphic_status' => 'outcome_unknown'])->save();
        $this->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('will not be retried automatically')->assertDontSee('Resume illustration processing')
            ->assertDontSee('action="'.$url.'"', false);
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        Http::assertNothingSent();
    }

    public function test_waiting_work_can_be_cancelled_without_premature_retry_or_losing_the_review_result(): void
    {
        $this->configure();
        $review = $this->review();
        $review->forceFill(['status' => 'waiting', 'next_attempt_at' => now()->addMinutes(5),
            'updated_at' => now()->subMinutes(3)])->save();
        $this->actingAs($this->author)->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('Waiting for the provider')->assertSee('Processing can resume from')
            ->assertSee('Cancel review processing')
            ->assertDontSee('action="'.route('catalogue.reviews.start', $review->id).'"', false);
        $this->post(route('catalogue.reviews.cancel', $review->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $review->fresh()->status);

        $review = $this->complete($this->review());
        $review->forceFill(['graphic_status' => 'waiting', 'graphic_next_attempt_at' => now()->addMinutes(5),
            'graphic_submission_key' => (string) Str::uuid7(), 'graphic_prompt' => 'A triangle outline.',
            'updated_at' => now()->subMinutes(3)])->save();
        $this->get(route('catalogue.reviews.show', $review->id))->assertOk()
            ->assertSee('waiting for the provider')->assertSee('Processing can resume from')
            ->assertSee('Cancel illustration processing')->assertDontSee('Resume illustration processing');
        $this->post(route('catalogue.reviews.cancel', $review->id))->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Illustration processing cancelled.');
        $this->assertSame('complete', $review->fresh()->status);
        $this->assertSame('cancelled', $review->fresh()->graphic_status);
        $this->assertNotNull($review->fresh()->result);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
