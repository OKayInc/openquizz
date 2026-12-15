<?php

namespace Tests\Feature;

use App\Domain\Questions\AudienceQuestion;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionClassification;
use App\Domain\Questions\QuestionClassificationOptions;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QuestionClassificationTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private TriviaEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
        $this->event = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        $this->actingAs($this->author);
    }

    private function content(array $fields = []): array
    {
        return array_replace([
            'prompt' => 'What is the capital of Canada?', 'answer_type' => 'text',
            'exact_answer' => 'Ottawa', 'alternative_answers' => ['City of Ottawa'],
        ], $fields);
    }

    private function catalogueForm(array $fields = []): array
    {
        return array_replace($this->content(), [
            'submission_key' => (string) Str::uuid7(), 'category' => 'Geography',
            'access' => 'free', 'source' => 'Original question', 'licence' => 'Free reuse',
        ], $fields);
    }

    private function createCatalogue(array $fields = []): CatalogueVersion
    {
        $response = $this->post(route('catalogue.questions.store'), $this->catalogueForm($fields))
            ->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
    }

    private function revise(CatalogueVersion $previous, array $fields = []): CatalogueVersion
    {
        $response = $this->put(route('catalogue.questions.update', $previous), $this->catalogueForm([
            'fingerprint' => ManageCatalogue::fingerprint($previous->fresh()), ...$fields,
        ]))->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
    }

    private function createQuestion(array $fields = [], ?TriviaEvent $event = null): TriviaQuestion
    {
        $event ??= $this->event;
        $this->post(route('events.questions.store', $event), $this->content($fields))
            ->assertSessionHasNoErrors()->assertRedirect();

        return $event->questions()->orderByDesc('position')->firstOrFail();
    }

    private function export(TriviaQuestion $question, array $fields = []): CatalogueVersion
    {
        $response = $this->post(route('catalogue.store', [$question->event, $question]), array_replace([
            'fingerprint' => CatalogueSnapshot::fingerprint($question->fresh(['category', 'images', 'options'])),
            'category' => 'Geography', 'access' => 'free', 'source' => 'Original question', 'licence' => 'Free reuse',
        ], $fields))->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
    }

    private function document(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());

        return new DOMXPath($document);
    }

    private function assertSelected(TestResponse $response, string $name, array $expected): void
    {
        $document = $this->document($response);
        $this->assertSame(1, $document->query('//select[@name="'.$name.'"]')->length);
        $selected = $document->query('//select[@name="'.$name.'"]//option[@selected]/@value');
        $values = [];
        foreach ($selected as $value) {
            $values[] = $value->nodeValue;
        }
        $this->assertEqualsCanonicalizing($expected, $values);
    }

    private function assertClassification(CatalogueVersion|TriviaQuestion $question, array $tags, ?string $education, ?string $country): void
    {
        $this->assertSame($tags, $question->audience_tags);
        $this->assertSame($education, $question->education_level);
        $this->assertSame($country, $question->country);
    }

    public function test_both_create_forms_use_selects_and_tags_with_canada_as_the_new_question_default(): void
    {
        foreach ([route('catalogue.questions.create'), route('events.questions.create', $this->event)] as $url) {
            $response = $this->get($url)->assertOk()->assertSee('Maximum education level')->assertSee('Intended audience');
            $this->assertSelected($response, 'education_level', ['']);
            $this->assertSelected($response, 'country', ['CA']);
            $this->assertSame(1, $this->document($response)->query('//select[@name="audience_tags[]"][@multiple]')->length);
            $response->assertDontSee('type="text" name="audience"', false);
        }
        $this->assertClassification($this->createCatalogue(), [], null, 'CA');
        $this->assertClassification($this->createQuestion(), [], null, 'CA');
    }

    public function test_catalogue_and_event_forms_save_normalized_tags_and_selectable_metadata(): void
    {
        $fields = [
            'audience_tags' => ['  Families  ', 'families', "Secondary \t students", 'Board-game fans', ''],
            'education_level' => 'Grade 6', 'country' => ' us ',
        ];
        $expected = ['Families', 'Secondary students', 'Board-game fans'];
        $version = $this->createCatalogue($fields);
        $question = $this->createQuestion($fields);
        foreach ([$version, $question] as $source) {
            $this->assertClassification($source, $expected, 'Grade 6', 'US');
        }
        foreach ([route('catalogue.questions.edit', $version), route('events.questions.edit', [$this->event, $question])] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertSelected($response, 'education_level', ['Grade 6']);
            $this->assertSelected($response, 'country', ['US']);
            $this->assertSelected($response, 'audience_tags[]', $expected);
        }
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('Maximum education level')
            ->assertSee('Grade 6')->assertSee('Board-game fans')->assertSee(QuestionClassificationOptions::countries()['US']);
    }

    public function test_validation_returns_selected_values_and_custom_tags_to_both_editors(): void
    {
        $fields = ['prompt' => '', 'audience_tags' => ['Chess club', 'Families'], 'education_level' => 'Grade 8', 'country' => 'MX'];
        $cases = [
            [route('catalogue.questions.create'), route('catalogue.questions.store'), $this->catalogueForm($fields)],
            [route('events.questions.create', $this->event), route('events.questions.store', $this->event), $this->content($fields)],
        ];
        foreach ($cases as [$editor, $endpoint, $data]) {
            $this->from($editor)->post($endpoint, $data)->assertRedirect($editor)->assertSessionHasErrors('prompt');
            $response = $this->get($editor)->assertOk();
            $this->assertSelected($response, 'education_level', ['Grade 8']);
            $this->assertSelected($response, 'country', ['MX']);
            $this->assertSelected($response, 'audience_tags[]', ['Chess club', 'Families']);
        }
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public function test_omitted_metadata_preserves_edits_and_explicit_empty_values_clear_it(): void
    {
        $fields = ['audience_tags' => ['Adults'], 'education_level' => 'Grade 12', 'country' => 'MX'];
        $version = $this->createCatalogue($fields);
        $question = $this->createQuestion($fields);
        $next = $this->revise($version);
        $this->patch(route('events.questions.update', [$this->event, $question]), $this->content())
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertClassification($next, ['Adults'], 'Grade 12', 'MX');
        $this->assertClassification($question->fresh(), ['Adults'], 'Grade 12', 'MX');

        $clear = ['audience_tags' => [''], 'education_level' => '', 'country' => ''];
        $cleared = $this->revise($next, $clear);
        $this->patch(route('events.questions.update', [$this->event, $question]), $this->content($clear))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertClassification($cleared, [], null, null);
        $this->assertClassification($question->fresh(), [], null, null);
        $this->assertClassification($version->fresh(), ['Adults'], 'Grade 12', 'MX');
        foreach ([route('catalogue.questions.edit', $cleared), route('events.questions.edit', [$this->event, $question])] as $url) {
            $this->assertSelected($this->get($url)->assertOk(), 'country', ['']);
        }
    }

    #[DataProvider('invalidClassification')]
    public function test_invalid_classification_is_rejected_by_both_question_endpoints(array $fields, string $error): void
    {
        $this->postJson(route('catalogue.questions.store'), $this->catalogueForm($fields))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->postJson(route('events.questions.store', $this->event), $this->content($fields))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public static function invalidClassification(): array
    {
        return [
            'tags must be a list' => [['audience_tags' => 'Adults, Families'], 'audience_tags'],
            'associative tag collection' => [['audience_tags' => ['group' => 'Adults']], 'audience_tags'],
            'nested tag' => [['audience_tags' => [['Adults']]], 'audience_tags.0'],
            'numeric tag' => [['audience_tags' => [42]], 'audience_tags.0'],
            'too many tags' => [['audience_tags' => array_map(fn ($i) => 'Audience '.$i, range(1, 21))], 'audience_tags'],
            'long tag' => [['audience_tags' => [str_repeat('a', 61)]], 'audience_tags.0'],
            'unlisted education' => [['education_level' => 'Unlisted school level'], 'education_level'],
            'education array' => [['education_level' => ['Grade 6']], 'education_level'],
            'unassigned country code' => [['country' => 'ZZ'], 'country'],
            'country name instead of code' => [['country' => 'Canada'], 'country'],
            'country array' => [['country' => ['CA']], 'country'],
        ];
    }

    public function test_legacy_values_are_retained_without_rewriting_history_or_allowing_new_unlisted_values(): void
    {
        $longAudience = trim(str_repeat('Legacy audience ', 6));
        $tags = ['Families', 'adults', 'Film club', $longAudience];
        $legacy = $this->createCatalogue();
        $legacy->forceFill([
            'audience' => "Families, adults;\nFilm club;".$longAudience, 'audience_tags' => null,
            'education_level' => 'Ontario senior level', 'country' => 'ZZ',
        ])->save();
        $before = $legacy->getAttributes();
        $edit = $this->get(route('catalogue.questions.edit', $legacy))->assertOk();
        $this->assertSelected($edit, 'education_level', ['Ontario senior level']);
        $this->assertSelected($edit, 'country', ['ZZ']);
        $this->assertSelected($edit, 'audience_tags[]', $tags);
        $next = $this->revise($legacy);
        $this->assertClassification($next, $tags, 'Ontario senior level', 'ZZ');
        $this->assertSame($before, $legacy->fresh()->getAttributes());

        $question = app(QuestionCatalogue::class)->import($this->author, $legacy, $this->event->id);
        $this->assertClassification($question, $tags, 'Ontario senior level', 'ZZ');
        $eventEdit = $this->get(route('events.questions.edit', [$this->event, $question]))->assertOk();
        $this->assertSelected($eventEdit, 'education_level', ['Ontario senior level']);
        $this->assertSelected($eventEdit, 'country', ['ZZ']);
        $this->patch(route('events.questions.update', [$this->event, $question]), $this->content([
            'education_level' => 'Ontario senior level', 'country' => 'ZZ',
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $this->patchJson(route('events.questions.update', [$this->event, $question]), $this->content([
            'education_level' => 'A different unlisted level', 'country' => 'XY',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['education_level', 'country']);
        $this->assertClassification($question->fresh(), $tags, 'Ontario senior level', 'ZZ');
        $this->assertSame($before, $legacy->fresh()->getAttributes());
    }

    public function test_legacy_audience_submission_is_normalized_into_tags(): void
    {
        $fields = ['audience' => " Families, ADULTS; families\nChess club"];
        $this->assertClassification($this->createCatalogue($fields), ['Families', 'ADULTS', 'Chess club'], null, 'CA');
        $this->assertClassification($this->createQuestion($fields), ['Families', 'ADULTS', 'Chess club'], null, 'CA');
    }

    public function test_import_edit_and_export_preserve_classification_and_the_original_statistics_link(): void
    {
        $fields = ['audience_tags' => ['Families'], 'education_level' => 'Grade 6', 'country' => 'CA'];
        $version = $this->createCatalogue([...$fields, 'language' => 'en-CA', 'time_limit_seconds' => 22]);
        $before = $version->getAttributes();
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->event->id, 'return_to_event' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('events.questions.index', $this->event));
        $question = $this->event->questions()->sole();
        $this->assertClassification($question, ['Families'], 'Grade 6', 'CA');

        $changed = ['audience_tags' => ['Adults', 'Trivia enthusiasts'], 'education_level' => 'Grade 8', 'country' => 'MX'];
        $this->patch(route('events.questions.update', [$this->event, $question]), $this->content([
            ...$changed, 'question_category_id' => $question->question_category_id, 'time_limit_seconds' => 22,
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $question->refresh();
        $this->assertClassification($question, ['Adults', 'Trivia enthusiasts'], 'Grade 8', 'MX');
        $this->assertSame($version->id, $question->catalogue_version_id);
        $this->assertSame(22, $question->timeLimitSeconds());
        $this->assertSame($this->event->fresh()->correct_points, $question->scoreRules()->correctPoints);
        $this->assertSame($before, $version->fresh()->getAttributes());

        $next = $this->export($question, ['previous_id' => $version->id]);
        $this->assertClassification($next, ['Adults', 'Trivia enthusiasts'], 'Grade 8', 'MX');
        $this->assertSame($version->catalogue_item_id, $next->catalogue_item_id);
        $this->assertSame(2, $next->revision);
        $this->assertSame('en-CA', $next->language);
        $this->assertSame($before, $version->fresh()->getAttributes());

        $ownQuestion = $this->createQuestion($fields);
        $export = $this->export($ownQuestion);
        $this->assertClassification($export, ['Families'], 'Grade 6', 'CA');
        $this->assertNotSame($next->catalogue_item_id, $export->catalogue_item_id);
        $public = AudienceQuestion::preview($this->event, $question);
        foreach (['audience_tags', 'education_level', 'country', 'exact_answer'] as $privateField) {
            $this->assertArrayNotHasKey($privateField, $public);
        }
    }

    public function test_duplicate_and_cross_event_copy_retain_tags_and_metadata_without_sharing_identity(): void
    {
        $fields = ['audience_tags' => ['Families', 'Board-game fans'], 'education_level' => 'Grade 6', 'country' => 'US'];
        $version = $this->createCatalogue($fields);
        $duplicate = app(ManageCatalogue::class)->duplicate($this->author, $version, (string) Str::uuid7());
        $this->assertClassification($duplicate, ['Families', 'Board-game fans'], 'Grade 6', 'US');
        $this->assertNotSame($version->catalogue_item_id, $duplicate->catalogue_item_id);

        $question = app(QuestionCatalogue::class)->import($this->author, $version, $this->event->id);
        $otherEvent = TriviaEvent::factory()->create(['created_by' => $this->author->id]);
        foreach ([$this->event, $otherEvent] as $target) {
            $this->post(route('events.questions.copy', $this->event), [
                'question_ids' => [$question->id], 'destination_event_id' => $target->id,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $copy = $target->questions()->orderByDesc('position')->firstOrFail();
            $this->assertNotSame($question->id, $copy->id);
            $this->assertClassification($copy, ['Families', 'Board-game fans'], 'Grade 6', 'US');
            $this->assertSame($version->id, $copy->catalogue_version_id);
        }
    }

    public function test_unknown_country_stays_unknown_when_existing_questions_are_reused(): void
    {
        $version = $this->createCatalogue(['country' => '']);
        $this->assertNull($version->country);
        $question = app(QuestionCatalogue::class)->import($this->author, $version, $this->event->id);
        $this->assertNull($question->country);
        $export = $this->export($question);
        $this->assertNull($export->country);
        $this->post(route('events.questions.copy', $this->event), [
            'question_ids' => [$question->id], 'destination_event_id' => $this->event->id,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->event->questions()->orderByDesc('position')->firstOrFail()->country);
        $this->assertNull($this->revise($version)->country);
    }

    public function test_pre_upgrade_event_questions_keep_linked_and_previous_revision_classification(): void
    {
        $version = $this->createCatalogue([
            'audience_tags' => ['Families'], 'education_level' => 'Grade 6', 'country' => 'MX',
        ]);
        $linked = $this->event->questions()->make($this->content());
        $linked->forceFill(['position' => 1, 'catalogue_version_id' => $version->id])->save();
        $this->assertNull($linked->fresh()->audience_tags);
        $editor = $this->get(route('events.questions.edit', [$this->event, $linked]))->assertOk();
        $this->assertSelected($editor, 'country', ['MX']);
        $this->assertSelected($editor, 'education_level', ['Grade 6']);
        $this->assertSelected($editor, 'audience_tags[]', ['Families']);
        $this->patch(route('events.questions.update', [$this->event, $linked]), $this->content())
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertClassification($linked->fresh(), ['Families'], 'Grade 6', 'MX');
        $this->assertSame($version->id, $linked->fresh()->catalogue_version_id);

        $unlinked = $this->event->questions()->make($this->content());
        $unlinked->forceFill(['position' => 2])->save();
        $this->assertNull($unlinked->fresh()->audience_tags);
        $saveForm = $this->get(route('catalogue.create', [$this->event, $unlinked]))->assertOk();
        foreach (['audience_tags[]', 'education_level', 'country'] as $field) {
            $this->assertSame(0, $this->document($saveForm)->query('//*[@name="'.$field.'"]')->length);
        }
        $next = $this->export($unlinked, ['previous_id' => $version->id]);
        $this->assertClassification($next, ['Families'], 'Grade 6', 'MX');

        $cleared = $this->createQuestion(['audience_tags' => [], 'education_level' => '', 'country' => '']);
        $explicit = $this->export($cleared, ['previous_id' => $next->id]);
        $this->assertClassification($explicit, [], null, null);
        $this->assertClassification($next->fresh(), ['Families'], 'Grade 6', 'MX');
    }

    public function test_classification_writes_remain_scoped_to_the_authorized_event(): void
    {
        $foreign = TriviaEvent::factory()->create();
        $question = $this->createQuestion(['audience_tags' => ['Families'], 'education_level' => 'Grade 6']);
        $before = QuestionClassification::values($question);
        $this->postJson(route('events.questions.store', $foreign), $this->content(['country' => 'MX']))->assertForbidden();
        $this->actingAs($foreign->creator)->patchJson(route('events.questions.update', [$this->event, $question]), $this->content([
            'audience_tags' => ['Changed by another host'], 'education_level' => 'Grade 12', 'country' => 'US',
        ]))->assertForbidden();
        $this->actingAs($this->author)->patchJson(route('events.questions.update', [$foreign, $question]), $this->content())
            ->assertForbidden();
        $this->assertSame($before, QuestionClassification::values($question->fresh()));
        $this->assertDatabaseCount('trivia_questions', 1);
        $this->assertDatabaseCount('catalogue_versions', 0);
    }
}
