<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\ManageQuestions;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Domain\Scoring\CatalogueStatistics;
use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'submission_key' => (string) Str::uuid7(),
            'prompt' => 'What is the capital of Canada?',
            'answer_type' => 'text',
            'exact_answer' => 'Ottawa',
            'alternative_answers' => "City of Ottawa\nOttawa, Ontario",
            'category' => 'Geography',
            'access' => 'free',
            'source' => 'Original question',
            'licence' => 'Free reuse',
        ], $overrides);
    }

    private function save(array $overrides = [], ?User $author = null): CatalogueVersion
    {
        $response = $this->actingAs($author ?? $this->author)
            ->post(route('catalogue.questions.store'), $this->form($overrides))
            ->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueVersion::query()->findOrFail(basename($response->headers->get('Location')));
    }

    private function revision(CatalogueVersion $version, array $overrides = []): array
    {
        return $this->form([
            'prompt' => $version->prompt,
            'exact_answer' => $version->snapshot['exact_answer'],
            'fingerprint' => ManageCatalogue::fingerprint($version->fresh()),
            ...$overrides,
        ]);
    }

    private function publish(CatalogueVersion $version): void
    {
        $catalogue = app(QuestionCatalogue::class);
        $catalogue->moderate($this->author, $version, 'submit');
        $catalogue->moderate(User::factory()->owner()->create(), $version, 'approve');
    }

    public function test_author_can_work_without_an_event_and_access_requires_eligibility(): void
    {
        $url = route('catalogue.questions.create');
        $this->get($url)->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create(['can_create_events' => true]);
        $this->actingAs($unverified)->get($url)->assertRedirect(route('verification.notice'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->post(route('catalogue.questions.store'), $this->form())->assertForbidden();

        $this->actingAs($this->author)->get(route('dashboard'))->assertOk()->assertSee('Question catalogue');
        $this->get($url)->assertOk();
        $version = $this->save();
        $this->assertSame($this->author->id, $version->item->owner_id);
        $this->assertSame('private', $version->status);
        $this->assertTrue(Str::isUuid($version->id, 7));
        $this->assertTrue(Str::isUuid($version->catalogue_item_id, 7));
        $this->assertDatabaseCount('trivia_events', 0);
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('Ottawa');

        $host = TriviaEvent::factory()->create()->creator;
        $this->actingAs($host)->get($url)->assertOk();
        $this->actingAs(User::factory()->owner()->create())->get($url)->assertOk();
    }

    #[DataProvider('questionFormats')]
    public function test_all_supported_formats_can_be_authored_directly(array $fields, ?string $expectedAnswer): void
    {
        $version = $this->save($fields);
        $this->assertSame($fields['answer_type'], $version->answer_type);
        $this->assertSame($expectedAnswer, $version->snapshot['exact_answer']);
        $this->assertArrayNotHasKey('snapshot', $version->toArray());
        if ($fields['answer_type'] === 'multiple_choice') {
            $this->assertCount(3, $version->snapshot['options']);
            $this->assertSame([false, true, false], array_column($version->snapshot['options'], 'is_correct'));
        }
        if ($fields['answer_type'] === 'text') {
            $this->assertSame(['City of Ottawa', 'Ottawa, Ontario'], $version->snapshot['alternative_answers']);
        }
    }

    public static function questionFormats(): array
    {
        return [
            'text with accepted alternatives' => [['answer_type' => 'text'], 'Ottawa'],
            'decimal beyond floating point precision' => [['answer_type' => 'number', 'exact_answer' => '9007199254740993.125'], '9007199254740993.125'],
            'calendar date' => [['answer_type' => 'date', 'exact_answer' => '2024-02-29'], '2024-02-29'],
            'multiple choice' => [['answer_type' => 'multiple_choice', 'options' => ['Toronto', 'Ottawa', 'Montreal'], 'correct_option' => 1], null],
        ];
    }

    public function test_original_language_metadata_and_recommendations_survive_save_without_changing_event_scoring(): void
    {
        $references = "https://example.org/reference-one\nhttps://example.org/reference-two";
        $version = $this->save([
            'prompt' => 'Quelle est la capitale du Canada ?', 'language' => 'FR-ca',
            'subcategory' => 'Canadian cities',
            'tags' => 'Canada, cities', 'difficulty' => 'easy', 'audience_tags' => ['Families'],
            'education_level' => 'Grade 6', 'country' => 'CA', 'geographic_relevance' => 'Ontario',
            'supporting_references' => $references, 'copyright' => 'Original text by the contributor',
            'recommended_correct_points' => 15, 'recommended_incorrect_penalty' => 35,
            'time_limit_seconds' => 22, 'valid_from' => '2026-01-01',
            'valid_until' => '2028-12-31', 'review_on' => '2027-06-01',
        ]);
        $this->assertSame('fr-CA', $version->language);
        $this->assertSame('Canadian cities', $version->subcategory);
        $this->assertNull($version->translation_of_id);
        $this->assertSame(['Families'], $version->audience_tags);
        $this->assertSame('Grade 6', $version->education_level);
        $this->assertSame('CA', $version->country);
        $this->assertSame('Ontario', $version->geographic_relevance);
        $this->assertSame($references, $version->supporting_references);
        $this->assertSame('Original text by the contributor', $version->copyright);
        $this->assertEquals(15, $version->recommended_correct_points);
        $this->assertEquals(35, $version->recommended_incorrect_penalty);
        $this->assertSame('2028-12-31', $version->valid_until->format('Y-m-d'));
        $this->assertSame('2027-06-01', $version->review_on->format('Y-m-d'));
        $this->assertSame(22, $version->snapshot['time_limit_seconds']);
        $this->get(route('catalogue.show', $version))->assertOk()
            ->assertSee('Canadian cities')->assertSee('Grade 6')->assertSee('Ontario');
        $this->get(route('catalogue.questions.edit', $version))->assertOk()->assertSee('fr-CA')->assertSee('Families');

        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id, 'correct_points' => 10, 'incorrect_penalty' => 20]);
        $copy = app(QuestionCatalogue::class)->import($this->author, $version, $event->id);
        $this->assertSame(22, $copy->time_limit_seconds);
        $this->assertSame(10, $copy->scoreRules()->correctPoints);
        $this->assertSame(20, $copy->scoreRules()->incorrectPenalty);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_content_and_metadata_are_rejected_without_records(array $changes, string $field): void
    {
        $this->actingAs($this->author)->postJson(route('catalogue.questions.store'), $this->form($changes))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertDatabaseCount('catalogue_versions', 0);
    }

    public static function invalidInputs(): array
    {
        return [
            'blank prompt' => [['prompt' => '   '], 'prompt'],
            'invalid calendar date' => [['answer_type' => 'date', 'exact_answer' => '2026-02-29'], 'exact_answer'],
            'scientific notation' => [['answer_type' => 'number', 'exact_answer' => '1e3'], 'exact_answer'],
            'grouped number' => [['answer_type' => 'number', 'exact_answer' => '1,000.25'], 'exact_answer'],
            'empty normalized answer' => [['exact_answer' => '!?'], 'exact_answer'],
            'duplicate answer options' => [['answer_type' => 'multiple_choice', 'options' => ['Same', 'Same'], 'correct_option' => 0], 'options'],
            'incorrect option index' => [['answer_type' => 'multiple_choice', 'options' => ['A', 'B'], 'correct_option' => 7], 'correct_option'],
            'zero timer' => [['time_limit_seconds' => 0], 'time_limit_seconds'],
            'excessive timer' => [['time_limit_seconds' => 3601], 'time_limit_seconds'],
            'equal reward and penalty' => [['recommended_correct_points' => 10, 'recommended_incorrect_penalty' => 10], 'recommended_incorrect_penalty'],
            'negative penalty' => [['recommended_correct_points' => 10, 'recommended_incorrect_penalty' => -20], 'recommended_incorrect_penalty'],
            'incomplete scoring pair' => [['recommended_correct_points' => 10], 'recommended_incorrect_penalty'],
            'country format' => [['country' => 'Canada'], 'country'],
            'language format' => [['language' => 'English or French'], 'language'],
            'backwards validity dates' => [['valid_from' => '2027-06-01', 'valid_until' => '2027-05-31'], 'valid_until'],
            'invalid review date' => [['review_on' => '2027-02-30'], 'review_on'],
            'missing request identity' => [['submission_key' => null], 'submission_key'],
        ];
    }

    public function test_owner_and_publication_cannot_be_selected_by_the_submitted_form(): void
    {
        $owner = User::factory()->owner()->create();
        $response = $this->actingAs($this->author)->postJson(route('catalogue.questions.store'), $this->form([
            'owner_id' => $owner->id, 'status' => 'published', 'revision' => 99,
            'reviewed_by' => $owner->id, 'reviewed_at' => now()->toDateTimeString(),
        ]));
        $this->assertContains($response->status(), [302, 422]);
        foreach (CatalogueVersion::all() as $version) {
            $this->assertSame($this->author->id, $version->item->owner_id);
            $this->assertSame('private', $version->status);
            $this->assertSame(1, $version->revision);
            $this->assertNull($version->reviewed_by);
            $this->assertNull($version->reviewed_at);
        }
    }

    public function test_create_retries_are_idempotent_and_reusing_a_key_with_changed_input_conflicts(): void
    {
        $data = $this->form();
        $url = route('catalogue.questions.store');
        $this->actingAs($this->author)->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $version = CatalogueVersion::sole();
        $this->post($url, array_reverse($data))->assertRedirect(route('catalogue.show', $version));
        $this->postJson($url, ['prompt' => 'A different question'] + $data)->assertStatus(409);
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
    }

    public function test_retrying_an_event_save_created_before_the_upgrade_keeps_its_identity(): void
    {
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $question = app(ManageQuestions::class)->save($this->author, $event, null, [
            'prompt' => 'Previously saved event question', 'answer_type' => 'text', 'exact_answer' => 'Answer',
        ]);
        $event->forceFill(['state' => EventState::Scheduled])->save();
        $data = [
            'fingerprint' => CatalogueSnapshot::fingerprint($question->fresh(['category', 'images', 'options'])),
            'category' => 'History', 'difficulty' => 'easy', 'tags' => 'Existing content',
            'source' => 'Original', 'licence' => 'Free reuse', 'access' => 'free',
        ];
        ksort($data);
        $item = new CatalogueItem;
        $item->forceFill([
            'owner_id' => $this->author->id,
            'creation_key' => hash('sha256', serialize([$this->author->id, $question->id, $data])),
        ])->save();
        $legacy = $item->versions()->make();
        $legacy->forceFill(['revision' => 1, 'status' => 'private', 'access' => 'free']);
        $written = [];
        CatalogueSnapshot::capture($question->fresh(['images', 'options']), $legacy, $written);

        $this->actingAs($this->author)->post(route('catalogue.store', [$event, $question]), $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('catalogue.show', $legacy));
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
    }

    public function test_saving_a_revision_from_an_event_preserves_extended_metadata(): void
    {
        $version = $this->save([
            'language' => 'en-CA', 'subcategory' => 'Cities', 'audience_tags' => ['Families'],
            'recommended_correct_points' => 5, 'recommended_incorrect_penalty' => 15,
            'review_on' => '2027-05-01',
        ]);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $question = app(QuestionCatalogue::class)->import($this->author, $version, $event->id);
        $question = app(ManageQuestions::class)->save($this->author, $event, $question->id, [
            'prompt' => 'An improved event question', 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
        ]);
        $response = $this->post(route('catalogue.store', [$event, $question]), [
            'previous_id' => $version->id,
            'fingerprint' => CatalogueSnapshot::fingerprint($question->fresh(['category', 'images', 'options'])),
            'category' => 'Geography', 'source' => 'Original question', 'licence' => 'Free reuse', 'access' => 'free',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $next = CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
        $this->assertSame('en-CA', $next->language);
        $this->assertSame('Cities', $next->subcategory);
        $this->assertSame(['Families'], $next->audience_tags);
        $this->assertSame(5, $next->recommended_correct_points);
        $this->assertSame('2027-05-01', $next->review_on->format('Y-m-d'));
        $this->assertSame(2, $next->revision);
    }

    public function test_revisions_preserve_published_content_and_event_copies_and_can_be_retried(): void
    {
        $first = $this->save();
        $this->publish($first);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $copy = app(QuestionCatalogue::class)->import($this->author, $first, $event->id);
        $data = $this->revision($first, ['prompt' => 'What city is Canada’s federal capital?']);
        $url = route('catalogue.questions.update', $first);
        $response = $this->actingAs($this->author)->put($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $second = CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
        $this->assertSame(2, $second->revision);
        $this->assertSame($first->catalogue_item_id, $second->catalogue_item_id);
        $this->assertSame('private', $second->status);
        $this->assertSame('published', $first->fresh()->status);
        $this->assertSame('What is the capital of Canada?', $copy->fresh()->prompt);
        $this->assertSame($first->id, $copy->catalogue_version_id);
        $this->put($url, $data)->assertRedirect(route('catalogue.show', $second));
        $this->putJson($url, $this->revision($first))->assertStatus(409);
        $this->assertDatabaseCount('catalogue_versions', 2);
        $this->get(route('catalogue.show', $first))->assertOk()->assertSee('v2');
    }

    public function test_pending_and_stale_forms_are_blocked_and_withdrawal_allows_a_new_revision(): void
    {
        $version = $this->save();
        $stale = $this->revision($version);
        $version->forceFill(['tags' => 'Changed after this form opened'])->save();
        $this->putJson(route('catalogue.questions.update', $version), $stale)
            ->assertUnprocessable()->assertJsonValidationErrors('fingerprint');
        app(QuestionCatalogue::class)->moderate($this->author, $version, 'submit');
        $this->get(route('catalogue.questions.edit', $version))->assertStatus(409);
        $this->putJson(route('catalogue.questions.update', $version), $this->revision($version))->assertStatus(409);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->patch(route('catalogue.moderate', $version), ['action' => 'withdraw'])
            ->assertRedirect(route('catalogue.show', $version));
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('Restore as a new revision');
        $this->get(route('catalogue.questions.edit', $version))->assertOk();
        $this->put(route('catalogue.questions.update', $version), $this->revision($version))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_private_mutations_cannot_be_used_by_another_host_or_system_owner(): void
    {
        $version = $this->save();
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $this->actingAs($outsider)->get(route('catalogue.questions.edit', $version))->assertNotFound();
            $this->putJson(route('catalogue.questions.update', $version), $this->revision($version))->assertNotFound();
            $this->postJson(route('catalogue.questions.duplicate', $version), ['submission_key' => (string) Str::uuid7()])->assertNotFound();
            $this->postJson(route('catalogue.questions.retire', $version))->assertNotFound();
        }
        $this->assertSame('private', $version->fresh()->status);
        $this->assertDatabaseCount('catalogue_items', 1);
    }

    public function test_translation_authoring_controls_and_lookup_are_unavailable(): void
    {
        $version = $this->save(['language' => 'en']);
        foreach ([route('catalogue.questions.create'), route('catalogue.questions.edit', $version)] as $url) {
            $this->get($url)->assertOk()->assertSee('Original language')
                ->assertSee('Translation support will be added later.')
                ->assertDontSee('Related translation')->assertDontSee('data-translation-picker', false)
                ->assertDontSee('name="translation_of_id"', false);
        }
        $this->get(route('catalogue.show', $version))->assertOk()->assertDontSee('Create translation');
        $this->getJson('/catalogue/translations?q=capital')->assertNotFound();
        $this->getJson(route('catalogue.questions.create', ['translation_of_id' => $version->catalogue_item_id]))
            ->assertUnprocessable()->assertJsonValidationErrors('translation_of_id');
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
    }

    public function test_translation_fields_are_rejected_without_creating_or_revising_questions(): void
    {
        $original = $this->save(['language' => 'en']);
        $version = $this->save(['language' => 'fr']);
        $this->postJson(route('catalogue.questions.store'), $this->form(['translation_of_id' => $original->catalogue_item_id]))
            ->assertUnprocessable()->assertJsonValidationErrors('translation_of_id');
        $this->putJson(route('catalogue.questions.update', $version), $this->revision($version, [
            'translation_of_id' => $original->catalogue_item_id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('translation_of_id');
        $this->assertNull($version->fresh()->translation_of_id);
        $this->assertDatabaseCount('catalogue_items', 2);
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_historical_translation_rows_media_and_event_copies_survive_a_new_revision(): void
    {
        $original = $this->save(['language' => 'en']);
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\x00\xff\x00\x00")).$chunk('IEND', '');
        $legacy = $this->save([
            'prompt' => 'Quelle est la capitale du Canada ?', 'language' => 'fr-CA',
            'question_images' => [UploadedFile::fake()->createWithContent('question.png', $png)],
        ]);
        $legacy->forceFill(['translation_of_id' => $original->catalogue_item_id])->save();
        $attributes = $legacy->fresh()->getAttributes();
        $image = $legacy->media()->sole();
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $eventQuestion = app(QuestionCatalogue::class)->import($this->author, $legacy, $event->id);
        $eventImage = $eventQuestion->images()->sole();

        $this->get(route('catalogue.show', $legacy))->assertOk()->assertSee('Ottawa')
            ->assertDontSee('Create translation')->assertDontSee('Related translations');
        $this->get(route('catalogue.questions.edit', $legacy))->assertOk()->assertSee('fr-CA')
            ->assertDontSee('name="translation_of_id"', false);
        $response = $this->put(route('catalogue.questions.update', $legacy), $this->revision($legacy, [
            'prompt' => 'Quelle ville est la capitale du Canada ?', 'language' => 'fr-CA',
            'prompt_image_ids' => [$image->id],
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $next = CatalogueVersion::findOrFail(basename($response->headers->get('Location')));

        $this->assertSame($attributes, $legacy->fresh()->getAttributes());
        $this->assertSame($image->getAttributes(), $legacy->media()->sole()->getAttributes());
        $this->assertSame($legacy->catalogue_item_id, $next->catalogue_item_id);
        $this->assertSame(2, $next->revision);
        $this->assertSame('fr-CA', $next->language);
        $this->assertNull($next->translation_of_id);
        $this->assertSame($legacy->snapshot, $next->snapshot);
        $this->assertSame($image->sha256, $next->media()->sole()->sha256);
        $this->assertNotSame($image->path, $next->media()->sole()->path);
        $this->assertSame($legacy->id, $eventQuestion->fresh()->catalogue_version_id);
        $this->assertSame('Quelle est la capitale du Canada ?', $eventQuestion->fresh()->prompt);
        $this->assertSame($eventImage->getAttributes(), $eventQuestion->images()->sole()->getAttributes());
        Storage::disk(QuestionMedia::DISK)->assertExists([$image->path, $next->media()->sole()->path, $eventImage->path]);
        $this->get(route('catalogue.show', $legacy))->assertOk()->assertSee('v2');

        $duplicate = app(ManageCatalogue::class)->duplicate($this->author, $legacy, (string) Str::uuid7());
        $this->assertNull($duplicate->translation_of_id);
        $this->assertSame($original->catalogue_item_id, $legacy->fresh()->translation_of_id);
    }

    public function test_duplicate_creates_an_independent_private_item_with_sources_and_no_statistics(): void
    {
        $original = $this->save(['language' => 'en', 'subcategory' => 'Cities']);
        $this->publish($original);
        $reader = User::factory()->create(['can_create_events' => true]);
        $key = (string) Str::uuid7();
        $response = $this->actingAs($reader)->post(route('catalogue.questions.duplicate', $original), ['submission_key' => $key])
            ->assertSessionHasNoErrors()->assertRedirect();
        $copy = CatalogueVersion::query()->where('catalogue_item_id', '!=', $original->catalogue_item_id)->sole();
        $response->assertRedirect(route('catalogue.questions.edit', $copy));
        $this->assertNotSame($original->catalogue_item_id, $copy->catalogue_item_id);
        $this->assertSame($reader->id, $copy->item->owner_id);
        $this->assertSame('private', $copy->status);
        $this->assertSame(1, $copy->revision);
        $this->assertSame($original->snapshot, $copy->snapshot);
        $this->assertSame($original->source, $copy->source);
        $this->assertSame($original->licence, $copy->licence);
        $this->assertSame('Cities', $copy->subcategory);
        $this->assertSame(0, app(CatalogueStatistics::class)->forVersion($copy)['appearances']);
        $this->post(route('catalogue.questions.duplicate', $original), ['submission_key' => $key])->assertRedirect(route('catalogue.questions.edit', $copy));
        $this->assertDatabaseCount('catalogue_items', 2);
    }

    public function test_paid_entries_and_competitors_cannot_duplicate_an_answer_key(): void
    {
        $paid = $this->save(['access' => 'paid', 'supporting_references' => 'The private answer is Ottawa.']);
        $this->publish($paid);
        $reader = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($reader)->get(route('catalogue.show', $paid))->assertOk()->assertDontSee('The private answer is Ottawa.');
        $this->postJson(route('catalogue.questions.duplicate', $paid), ['submission_key' => (string) Str::uuid7()])->assertForbidden();

        $free = $this->save(['prompt' => 'Another free question']);
        $this->publish($free);
        $event = TriviaEvent::factory()->create(['state' => EventState::Live]);
        $event->registrations()->make()->forceFill(['user_id' => $reader->id])->save();
        $this->actingAs($reader)->postJson(route('catalogue.questions.duplicate', $free), ['submission_key' => (string) Str::uuid7()])->assertForbidden();
        $this->assertDatabaseCount('catalogue_items', 2);
    }

    public function test_retirement_removes_active_versions_and_prevents_new_imports_without_touching_copies(): void
    {
        $first = $this->save();
        $this->publish($first);
        $event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $copy = app(QuestionCatalogue::class)->import($this->author, $first, $event->id);
        $second = app(ManageCatalogue::class)->save($this->author, $first, $this->revision($first, ['prompt' => 'Updated question']));
        $this->actingAs($this->author)->post(route('catalogue.questions.retire', $second))->assertRedirect();
        $this->assertSame(['retired', 'retired'], $first->item->versions()->orderBy('revision')->pluck('status')->all());
        $this->assertSame($first->id, $copy->fresh()->catalogue_version_id);
        $this->assertSame('What is the capital of Canada?', $copy->prompt);
        $target = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        foreach ([$first, $second] as $retired) {
            $this->postJson(route('catalogue.import', $retired), ['destination_event_id' => $target->id])->assertStatus(409);
        }
        $this->get(route('catalogue.show', $first))->assertOk()->assertSee('Ottawa');
        $this->assertDatabaseCount('trivia_questions', 1);
    }

    public function test_bulk_retirement_checks_every_owner_before_changing_any_item(): void
    {
        $mine = $this->save();
        $foreign = $this->save(['prompt' => 'Foreign question'], User::factory()->create(['can_create_events' => true]));
        $response = $this->actingAs($this->author)->postJson(route('catalogue.bulk'), [
            'version_ids' => [$mine->id, $foreign->id], 'action' => 'retire', 'submission_key' => (string) Str::uuid7(),
        ]);
        $this->assertContains($response->status(), [403, 404]);
        $this->assertSame('private', $mine->fresh()->status);
        $this->assertSame('private', $foreign->fresh()->status);
    }

    public function test_bulk_submission_is_atomic_when_one_item_lacks_attribution(): void
    {
        $ready = $this->save();
        $incomplete = $this->save(['source' => null, 'licence' => null]);
        $this->postJson(route('catalogue.bulk'), [
            'version_ids' => [$ready->id, $incomplete->id], 'action' => 'submit', 'submission_key' => (string) Str::uuid7(),
        ])->assertUnprocessable();
        $this->assertSame('private', $ready->fresh()->status);
        $this->assertSame('private', $incomplete->fresh()->status);
    }

    public function test_bulk_duplicate_can_be_retried_and_limits_are_validated(): void
    {
        $one = $this->save();
        $two = $this->save(['prompt' => 'A second question']);
        $data = ['version_ids' => [$one->id, $two->id], 'action' => 'duplicate', 'submission_key' => (string) Str::uuid7()];
        $this->post(route('catalogue.bulk'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('catalogue.bulk'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('catalogue_items', 4);
        $this->assertDatabaseCount('catalogue_versions', 4);
        $this->postJson(route('catalogue.bulk'), ['version_ids' => [], ...array_diff_key($data, ['version_ids' => true])])
            ->assertUnprocessable()->assertJsonValidationErrors('version_ids');
        $this->postJson(route('catalogue.bulk'), [
            'version_ids' => array_map(fn () => (string) Str::uuid7(), range(1, 51)),
            'action' => 'retire', 'submission_key' => (string) Str::uuid7(),
        ])->assertUnprocessable()->assertJsonValidationErrors('version_ids');
    }

    public function test_new_filters_keep_private_catalogues_isolated_and_do_not_render_answers(): void
    {
        $this->save(['prompt' => 'French Canadian geography', 'language' => 'fr-CA', 'subcategory' => 'Cities']);
        $this->save(['prompt' => 'English science', 'language' => 'en-CA', 'subcategory' => 'Physics']);
        $this->save(['prompt' => 'Someone else’s French question', 'language' => 'fr-CA', 'subcategory' => 'Cities'], User::factory()->create(['can_create_events' => true]));
        $this->actingAs($this->author)->get(route('catalogue.index', ['language' => 'fr-CA', 'subcategory' => 'Cities', 'status' => 'private']))
            ->assertOk()->assertSee('French Canadian geography')->assertDontSee('English science')
            ->assertDontSee('Someone else’s French question')->assertDontSee('Ottawa');
    }

    public function test_author_rating_is_distinct_from_unmeasured_gameplay_difficulty(): void
    {
        $this->save(['difficulty' => 'easy']);
        $this->get(route('catalogue.index'))->assertOk()
            ->assertSee('Author rating Easy')->assertSee('Gameplay rating Unrated')->assertDontSee('Gameplay rating Easy');
    }

    public function test_review_reminder_uses_the_viewers_local_calendar_date(): void
    {
        $this->author->forceFill(['timezone' => 'America/Toronto'])->save();
        $version = $this->save(['review_on' => '2026-12-15']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 01:00:00', 'UTC'));
        $this->get(route('catalogue.show', $version))->assertOk()->assertDontSee('The recommended review date has arrived.');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 05:00:00', 'UTC'));
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('The recommended review date has arrived.');
        $this->travelBack();
    }
}
