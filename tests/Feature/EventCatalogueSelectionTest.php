<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\ManageQuestions;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EventCatalogueSelectionTest extends TestCase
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
        $this->event = TriviaEvent::factory()->create([
            'created_by' => $this->author->id, 'name' => 'Friday family trivia',
            'correct_points' => 10, 'incorrect_penalty' => 20,
        ]);
    }

    private function version(array $fields = [], ?User $owner = null, ?CatalogueVersion $previous = null): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($owner ?? $this->author, $previous, array_replace([
            'submission_key' => (string) Str::uuid7(),
            'fingerprint' => $previous ? ManageCatalogue::fingerprint($previous->fresh()) : null,
            'prompt' => 'Catalogue selection: capital of Canada?',
            'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'alternative_answers' => ['City of Ottawa'],
            'category' => 'Geography', 'access' => 'free',
            'source' => 'Original question', 'licence' => 'Free reuse',
        ], $fields));
    }

    private function publish(CatalogueVersion $version): void
    {
        $catalogue = app(QuestionCatalogue::class);
        $catalogue->moderate(User::findOrFail($version->item->owner_id), $version, 'submit');
        $catalogue->moderate(User::factory()->owner()->create(), $version, 'approve');
    }

    private function assertHasLink(TestResponse $response, string $url): void
    {
        $normalize = function (string $url): string {
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            ksort($query);

            return parse_url($url, PHP_URL_PATH).'?'.http_build_query($query);
        };
        preg_match_all('/<a\b[^>]*\bhref="([^"]+)"/u', $response->getContent(), $matches);
        $links = array_map(fn ($href) => $normalize(html_entity_decode($href, ENT_QUOTES | ENT_HTML5)), $matches[1]);
        $this->assertContains($normalize($url), $links, "Expected a link to {$url}.");
    }

    public function test_draft_question_bank_offers_manual_creation_and_catalogue_selection(): void
    {
        $response = $this->actingAs($this->author)->get(route('events.questions.index', $this->event))
            ->assertOk()->assertSee('Include from catalogue')->assertSee('Add question');
        $this->assertHasLink($response, route('catalogue.index', ['destination_event_id' => $this->event->id]));
        $this->assertHasLink($response, route('events.questions.create', $this->event));
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('catalogue_items', 0);

        $this->event->forceFill(['state' => EventState::Scheduled])->save();
        $this->get(route('events.questions.index', $this->event))->assertOk()->assertDontSee('Include from catalogue');
    }

    public function test_destination_survives_catalogue_navigation_filters_pagination_and_revision_history(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->version(['prompt' => "Catalogue selection question {$i}"]);
        }
        $first = $this->version();
        $latest = $this->version(['prompt' => 'Catalogue selection: revised capital question'], previous: $first);
        $destination = ['destination_event_id' => $this->event->id];
        $filters = [...$destination, 'scope' => 'mine', 'q' => 'Catalogue selection', 'category' => 'Geography'];
        $list = $this->actingAs($this->author)->get(route('catalogue.index', $filters))
            ->assertOk()->assertSee($this->event->name)->assertDontSee('City of Ottawa')
            ->assertSee('type="hidden" name="destination_event_id" value="'.$this->event->id.'"', false);
        $this->assertHasLink($list, route('catalogue.index', $destination));
        $this->assertHasLink($list, route('catalogue.index', [...$destination, 'scope' => 'global']));
        $this->assertHasLink($list, route('catalogue.index', [...$destination, 'scope' => 'mine']));
        $this->assertHasLink($list, route('catalogue.index', [...$filters, 'page' => 2]));
        $this->assertHasLink($list, route('catalogue.show', ['version' => $latest->id, ...$destination]));
        $this->assertHasLink($list, route('events.questions.index', $this->event));
        $this->get(route('catalogue.index', [...$filters, 'page' => 2]))->assertOk()->assertSee($this->event->name);

        $preview = $this->get(route('catalogue.show', ['version' => $latest->id, ...$destination]))
            ->assertOk()->assertSee($this->event->name)
            ->assertSee('type="hidden" name="destination_event_id" value="'.$this->event->id.'"', false)
            ->assertSee('name="return_to_event" value="1"', false);
        $this->assertHasLink($preview, route('catalogue.index', [...$destination, 'scope' => 'mine']));
        $this->assertHasLink($preview, route('catalogue.show', ['version' => $first->id, ...$destination]));
        $this->assertHasLink($preview, route('catalogue.show', ['version' => $latest->id, ...$destination]));
        $this->assertHasLink($preview, route('events.questions.index', $this->event));
        $this->assertDoesNotMatchRegularExpression('/<select[^>]+name="destination_event_id"/', $preview->getContent());
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('trivia_events', 1);
    }

    public function test_foreign_destination_is_rejected_without_disclosing_its_name_or_creating_content(): void
    {
        $version = $this->version();
        $foreign = TriviaEvent::factory()->create(['name' => 'Confidential destination event']);
        $destination = ['destination_event_id' => $foreign->id];
        $this->actingAs($this->author)->get(route('catalogue.index', $destination))
            ->assertForbidden()->assertDontSee($foreign->name);
        $this->get(route('catalogue.show', ['version' => $version->id, ...$destination]))
            ->assertForbidden()->assertDontSee($foreign->name);
        $this->postJson(route('catalogue.import', $version), [...$destination, 'return_to_event' => 1])
            ->assertForbidden()->assertDontSee($foreign->name);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('trivia_events', 2);
    }

    public function test_assigned_cohost_can_select_a_destination_but_revoked_authority_blocks_import(): void
    {
        $version = $this->version();
        $destination = TriviaEvent::factory()->create();
        $destination->hosts()->attach($this->author);
        $context = ['destination_event_id' => $destination->id];
        $this->actingAs($this->author)->get(route('catalogue.index', $context))->assertOk()->assertSee($destination->name);
        $this->get(route('catalogue.show', ['version' => $version->id, ...$context]))->assertOk();
        $destination->hosts()->detach($this->author);
        $this->postJson(route('catalogue.import', $version), [...$context, 'return_to_event' => 1])->assertForbidden();
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public function test_invalid_or_missing_destinations_are_rejected_without_creating_events(): void
    {
        $version = $this->version();
        foreach (['not-a-uuid' => 422, (string) Str::uuid7() => 404] as $id => $status) {
            $context = ['destination_event_id' => $id];
            $this->actingAs($this->author)->getJson(route('catalogue.index', $context))->assertStatus($status);
            $this->getJson(route('catalogue.show', ['version' => $version->id, ...$context]))->assertStatus($status);
            $this->postJson(route('catalogue.import', $version), [...$context, 'return_to_event' => 1])->assertStatus($status);
        }
        $this->assertDatabaseCount('trivia_events', 1);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    #[DataProvider('lockedEventStates')]
    public function test_destination_must_remain_a_draft_for_preview_and_import(EventState $state): void
    {
        $version = $this->version();
        $context = ['destination_event_id' => $this->event->id];
        $this->actingAs($this->author)->get(route('catalogue.show', ['version' => $version->id, ...$context]))->assertOk();
        $this->event->forceFill(['state' => $state])->save();
        $this->getJson(route('catalogue.index', $context))->assertUnprocessable();
        $this->getJson(route('catalogue.show', ['version' => $version->id, ...$context]))->assertUnprocessable();
        $this->postJson(route('catalogue.import', $version), [...$context, 'return_to_event' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public static function lockedEventStates(): array
    {
        return [
            'scheduled' => [EventState::Scheduled],
            'live' => [EventState::Live],
            'paused' => [EventState::Paused],
            'completed' => [EventState::Completed],
            'cancelled' => [EventState::Cancelled],
        ];
    }

    public function test_private_and_approved_global_questions_can_be_included_in_the_same_event(): void
    {
        $private = $this->version();
        $publisher = User::factory()->create(['can_create_events' => true]);
        $global = $this->version(['prompt' => 'Approved question from another author'], $publisher);
        $this->publish($global);
        $context = ['destination_event_id' => $this->event->id];
        $this->actingAs($this->author)->get(route('catalogue.index', $context))
            ->assertOk()->assertSee($private->prompt)->assertDontSee($global->prompt);
        $this->get(route('catalogue.index', [...$context, 'scope' => 'global']))
            ->assertOk()->assertSee($global->prompt)->assertDontSee($private->prompt);
        foreach ([$private, $global] as $version) {
            $this->get(route('catalogue.show', ['version' => $version->id, ...$context]))->assertOk();
            $this->post(route('catalogue.import', $version), [...$context, 'return_to_event' => 1])
                ->assertSessionHasNoErrors()->assertRedirect(route('events.questions.index', $this->event));
        }
        $copies = $this->event->questions()->orderBy('position')->get();
        $this->assertSame([$private->id, $global->id], $copies->pluck('catalogue_version_id')->all());
        $this->assertSame([1, 2], $copies->pluck('position')->all());
        $this->assertNotSame($copies[0]->id, $copies[1]->id);
        $this->assertDatabaseCount('catalogue_items', 2);
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_inclusion_preserves_version_identity_and_independent_media_and_rejects_repeats(): void
    {
        $image = UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
        $version = $this->version([
            'question_images' => [$image], 'time_limit_seconds' => 22,
            'recommended_correct_points' => 15, 'recommended_incorrect_penalty' => 35,
        ]);
        $data = ['destination_event_id' => $this->event->id, 'return_to_event' => 1];
        $this->actingAs($this->author)->post(route('catalogue.import', $version), $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('events.questions.index', $this->event));
        $copy = $this->event->questions()->sole();
        $this->assertSame($version->id, $copy->catalogue_version_id);
        $this->assertSame(22, $copy->time_limit_seconds);
        $this->assertSame(10, $copy->scoreRules()->correctPoints);
        $this->assertSame(20, $copy->scoreRules()->incorrectPenalty);
        $originalImage = $version->media()->sole();
        $copiedImage = $copy->images()->sole();
        $this->assertNotSame($originalImage->id, $copiedImage->id);
        $this->assertNotSame($originalImage->path, $copiedImage->path);
        $this->assertSame($originalImage->sha256, $copiedImage->sha256);
        $disk = Storage::disk(QuestionMedia::DISK);
        $before = $disk->allFiles();
        $this->postJson(route('catalogue.import', $version), $data)
            ->assertUnprocessable()->assertJsonValidationErrors('destination_event_id');
        $this->assertSame($before, $disk->allFiles());
        $this->assertDatabaseCount('trivia_questions', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);

        app(ManageQuestions::class)->save($this->author, $this->event, $copy->id, [
            'prompt' => 'Event-specific wording', 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'alternative_answers' => ['City of Ottawa'],
        ]);
        $this->assertNull($copy->fresh()->catalogue_version_id);
        $this->assertSame('Catalogue selection: capital of Canada?', $version->fresh()->prompt);
        $disk->assertExists($originalImage->path);
    }

    public function test_standalone_catalogue_import_keeps_destination_picker_and_redirects_to_editor(): void
    {
        $version = $this->version();
        $preview = $this->actingAs($this->author)->get(route('catalogue.show', $version))->assertOk();
        $this->assertMatchesRegularExpression('/<select[^>]+name="destination_event_id"/', $preview->getContent());
        $preview->assertDontSee('name="return_to_event"', false);
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->event->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('events.questions.edit', [$this->event, $this->event->questions()->sole()]));
    }

    public function test_context_does_not_unlock_private_paid_or_retired_questions(): void
    {
        $publisher = User::factory()->create(['can_create_events' => true]);
        $private = $this->version(['prompt' => 'Private question belonging to someone else'], $publisher);
        $paid = $this->version(['access' => 'paid'], $publisher);
        $this->publish($paid);
        $retired = $this->version(['prompt' => 'Retired question in my catalogue']);
        app(ManageCatalogue::class)->retire($this->author, $retired);
        $context = ['destination_event_id' => $this->event->id];
        $this->actingAs($this->author)->get(route('catalogue.show', ['version' => $private->id, ...$context]))
            ->assertNotFound()->assertDontSee($private->prompt);
        $this->postJson(route('catalogue.import', $private), [...$context, 'return_to_event' => 1])->assertNotFound();
        $this->get(route('catalogue.show', ['version' => $paid->id, ...$context]))
            ->assertOk()->assertSee('Paid entry')->assertDontSee('Ottawa')->assertDontSee('name="return_to_event"', false);
        $this->postJson(route('catalogue.import', $paid), [...$context, 'return_to_event' => 1])->assertForbidden();
        $this->get(route('catalogue.show', ['version' => $retired->id, ...$context]))
            ->assertOk()->assertDontSee('name="return_to_event"', false);
        $this->postJson(route('catalogue.import', $retired), [...$context, 'return_to_event' => 1])->assertStatus(409);
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public function test_active_competitors_cannot_use_a_destination_context_to_reveal_global_answers(): void
    {
        $publisher = User::factory()->create(['can_create_events' => true]);
        $version = $this->version([], $publisher);
        $this->publish($version);
        $live = TriviaEvent::factory()->create(['state' => EventState::Live]);
        $registration = $live->registrations()->make();
        $registration->user_id = $this->author->id;
        $registration->save();
        $context = ['destination_event_id' => $this->event->id];
        foreach ([EventState::Live, EventState::Paused] as $state) {
            $live->forceFill(['state' => $state])->save();
            $this->actingAs($this->author)->get(route('catalogue.index', [...$context, 'scope' => 'global']))
                ->assertForbidden()->assertDontSee($version->prompt);
            $this->get(route('catalogue.show', ['version' => $version->id, ...$context]))
                ->assertForbidden()->assertDontSee('Ottawa');
            $this->postJson(route('catalogue.import', $version), [...$context, 'return_to_event' => 1])->assertForbidden();
        }
        $this->assertDatabaseCount('trivia_questions', 0);
    }
}
