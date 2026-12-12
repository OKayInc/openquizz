<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\ManageQuestions;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuestionCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private TriviaEvent $source;

    private TriviaEvent $target;

    private User $admin;

    private TriviaQuestion $question;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(QuestionMedia::DISK);
        $this->source = TriviaEvent::factory()->create();
        $this->target = TriviaEvent::factory()->create();
        $this->admin = User::factory()->owner()->create();
        $this->question = app(ManageQuestions::class)->save($this->source->creator, $this->source, null, [
            'prompt' => 'Capital of Canada?', 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'alternative_answers' => ['City of Ottawa'], 'time_limit_seconds' => 12, 'answer_mode' => 'direct',
        ]);
    }

    private function form(array $data = []): array
    {
        return array_replace([
            'fingerprint' => CatalogueSnapshot::fingerprint($this->question->fresh(['category', 'options', 'images'])),
            'category' => 'Geography', 'tags' => 'Civics, Grade 6', 'difficulty' => 'easy',
            'source' => 'Original', 'licence' => 'Free reuse', 'access' => 'free',
        ], $data);
    }

    private function save(array $data = []): CatalogueVersion
    {
        $this->actingAs($this->source->creator)->post(route('catalogue.store', [$this->source, $this->question]), $this->form($data))
            ->assertSessionHasNoErrors()->assertRedirect();
        $version = CatalogueVersion::query()->orderByDesc('revision')->firstOrFail();
        $this->assertSame('private', $version->status);
        $this->assertTrue(Str::isUuid($version->id, 7));
        $this->assertArrayNotHasKey('snapshot', $version->toArray());

        return $version;
    }

    private function publish(CatalogueVersion $version): void
    {
        $url = route('catalogue.moderate', $version);
        $this->actingAs($this->source->creator)->patch($url, ['action' => 'submit'])->assertRedirect();
        $this->actingAs($this->admin)->patch($url, ['action' => 'approve'])->assertRedirect();
        $this->assertSame('published', $version->fresh()->status);
    }

    public function test_private_by_default_and_explicitly_reviewed_shared_questions(): void
    {
        $this->actingAs($this->source->creator)->get(route('events.questions.index', $this->source))->assertOk()->assertSee('Save to my catalogue');
        $this->get(route('catalogue.create', [$this->source, $this->question]))->assertOk()->assertSee($this->form()['fingerprint']);
        $version = $this->save(['status' => 'published', 'owner_id' => $this->admin->id]);
        $detail = route('catalogue.show', $version);
        $action = route('catalogue.moderate', $version);
        $this->assertSame($version->id, $this->question->fresh()->catalogue_version_id);
        $this->assertSame($this->source->created_by, $version->item->owner_id);
        $this->get($detail)->assertOk()->assertSee('City of Ottawa')->assertSee('Submit for global review');
        $this->get(route('catalogue.index'))->assertOk()->assertSee('Capital of Canada?')->assertDontSee('Ottawa');
        $this->actingAs($this->admin)->get($detail)->assertNotFound();
        $this->actingAs($this->target->creator)->get($detail)->assertNotFound();
        $this->get(route('catalogue.index', ['q' => 'Grade 6']))->assertDontSee('Capital of Canada?');
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertNotFound();
        $this->actingAs($this->source->creator)->patch($action, ['action' => 'submit'])->assertRedirect();
        $this->patch($action, ['action' => 'approve'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('catalogue.index', ['scope' => 'review']))->assertOk()->assertSee('Capital of Canada?');
        $this->get($detail)->assertOk()->assertSee('Ottawa');
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertForbidden();
        $this->patch($action, ['action' => 'approve'])->assertRedirect();
        $this->patch($action, ['action' => 'approve'])->assertStatus(409);
        $this->actingAs($this->target->creator)->get(route('catalogue.index', ['scope' => 'global', 'q' => 'civics', 'category' => 'Geography', 'difficulty' => 'easy']))
            ->assertOk()->assertSee('Capital of Canada?')->assertDontSee('Ottawa');
        $this->get(route('catalogue.index', ['scope' => 'global', 'access' => 'paid']))->assertDontSee('Capital of Canada?');
        $this->get(route('catalogue.index', ['scope' => 'review']))->assertForbidden();
        $this->get($detail)->assertOk()->assertSee('Ottawa')->assertDontSee('Publish globally');
        $this->actingAs(User::factory()->create())->get(route('catalogue.index'))->assertForbidden();
        $this->get($detail)->assertForbidden();
    }

    public function test_replaying_a_save_from_a_locked_event_does_not_duplicate_the_question(): void
    {
        $this->source->forceFill(['state' => EventState::Scheduled])->save();
        $data = $this->form();
        $url = route('catalogue.store', [$this->source, $this->question]);
        $this->actingAs($this->source->creator)->post($url, $data)->assertSessionHasNoErrors();
        $saved = CatalogueVersion::sole();
        $this->post($url, array_reverse($data))->assertRedirect(route('catalogue.show', $saved));
        $this->assertDatabaseCount('catalogue_items', 1);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertNull($this->question->fresh()->catalogue_version_id);
    }

    public function test_revisions_preserve_event_copies_and_require_new_approval(): void
    {
        $first = $this->save();
        $this->publish($first);
        $actor = $this->target->creator;
        $url = route('catalogue.import', $first);
        $data = ['destination_event_id' => $this->target->id];
        $this->actingAs($actor)->post($url, $data)->assertRedirect();
        $this->post($url, $data)->assertSessionHasErrors('destination_event_id');
        $copy = $this->target->questions()->sole();
        $this->assertSame($first->id, $copy->catalogue_version_id);
        $this->assertSame('Geography', $copy->category->name);
        $this->assertSame(12, $copy->time_limit_seconds);
        $this->assertSame(['City of Ottawa'], $copy->alternative_answers);
        $this->assertSame($this->target->fresh()->correct_points, $copy->scoreRules()->correctPoints);
        $this->question->update(['prompt' => 'New private prompt']);
        $next = $this->save(['previous_id' => $first->id]);
        $this->assertSame(2, $next->revision);
        $this->assertSame($first->catalogue_item_id, $next->catalogue_item_id);
        $this->post(route('catalogue.store', [$this->source, $this->question]), $this->form(['previous_id' => $first->id]))->assertStatus(409);
        $this->actingAs($actor)->get(route('catalogue.show', $next))->assertNotFound();
        $this->get(route('catalogue.show', $first))->assertOk()->assertSee('Capital of Canada?');
        $this->publish($next);
        $this->actingAs($actor)->get(route('catalogue.show', $first))->assertNotFound();
        $this->get(route('catalogue.show', $next))->assertOk()->assertSee('New private prompt');
        $this->assertSame('Capital of Canada?', $copy->fresh()->prompt);
        $this->actingAs($this->source->creator)->get(route('catalogue.show', $first))->assertOk()->assertSee('v2');
        $this->patch(route('catalogue.moderate', $next), ['action' => 'withdraw'])->assertRedirect();
        $this->actingAs($actor)->get(route('catalogue.show', $next))->assertNotFound();
        $this->assertSame($first->id, $copy->fresh()->catalogue_version_id);
    }

    public function test_source_permissions_stale_form_licence_and_destination_authority(): void
    {
        $save = route('catalogue.store', [$this->source, $this->question]);
        $old = $this->form();
        $this->actingAs($this->target->creator)->post($save, $old)->assertForbidden();
        $this->post(route('catalogue.store', [$this->target, $this->question]), $old)->assertNotFound();
        $this->question->update(['exact_answer' => 'Edited']);
        $this->actingAs($this->source->creator)->post($save, $old)->assertSessionHasErrors('question');
        $version = $this->save(['licence' => null]);
        $this->patch(route('catalogue.moderate', $version), ['action' => 'submit'])->assertSessionHasErrors('licence');
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertForbidden();
        $this->target->hosts()->attach($this->source->creator);
        $this->target->state = EventState::Scheduled;
        $this->target->save();
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertStatus(422);
        $this->assertSame(0, $this->target->questions()->count());
    }

    public function test_paid_entries_and_active_competitors_cannot_bypass_access_controls(): void
    {
        $paid = $this->save(['access' => 'paid']);
        $this->publish($paid);
        $this->actingAs($this->target->creator)->get(route('catalogue.show', $paid))->assertOk()->assertSee('Paid entry')->assertDontSee('Ottawa');
        $this->post(route('catalogue.import', $paid), ['destination_event_id' => $this->target->id])->assertForbidden();
        $version = $this->save(['previous_id' => $paid->id]);
        $this->publish($version);
        foreach ([$this->target->creator, $this->admin] as $user) {
            $registration = $this->source->registrations()->make();
            $registration->user_id = $user->id;
            $registration->save();
            foreach ([EventState::Live, EventState::Paused] as $state) {
                $this->source->state = $state;
                $this->source->save();
                $this->actingAs($user)->get(route('catalogue.index', ['scope' => 'global']))->assertForbidden();
                $this->get(route('catalogue.show', $version))->assertForbidden();
                $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertForbidden();
                $this->get(route('events.questions.index', $this->source))->assertForbidden();
                $this->get(route('events.preview', $this->source))->assertForbidden();
                $this->post(route('events.questions.copy', $this->source), [
                    'destination_event_id' => $this->target->id, 'question_ids' => [$this->question->id],
                ])->assertForbidden();
                $this->get(route('catalogue.create', [$this->source, $this->question]))->assertForbidden();
                $this->post(route('catalogue.store', [$this->source, $this->question]), $this->form())->assertForbidden();
            }
        }
    }

    public function test_private_reuse_and_overrides_do_not_merge_changed_content_into_catalogue_statistics(): void
    {
        $version = $this->save();
        $host = $this->source->creator;
        $this->target->hosts()->attach($host);
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertRedirect();
        $copy = $this->target->questions()->sole();
        $fields = [
            'prompt' => $copy->prompt, 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'alternative_answers' => ['City of Ottawa'], 'time_limit_seconds' => 90, 'answer_mode' => 'buzzer',
        ];
        $manager = app(ManageQuestions::class);
        $manager->save($host, $this->target, $copy->id, $fields);
        $this->assertSame($version->id, $copy->fresh()->catalogue_version_id);
        $manager->save($host, $this->target, $copy->id, [...$fields, 'alternative_answers' => ['Ottawa, Ontario']]);
        $this->assertNull($copy->fresh()->catalogue_version_id);
        $this->assertSame(['City of Ottawa'], $version->fresh()->snapshot['alternative_answers']);
        $this->target->hosts()->detach($host);
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertForbidden();
    }

    public function test_moderation_and_changes_require_the_current_authorized_version(): void
    {
        $version = $this->save();
        $url = route('catalogue.moderate', $version);
        $this->patch($url, ['action' => 'submit'])->assertRedirect();
        $revision = $this->form(['previous_id' => $version->id]);
        $save = route('catalogue.store', [$this->source, $this->question]);
        $this->post($save, $revision)->assertStatus(409);
        $this->actingAs($this->admin)->post($save, $revision)->assertNotFound();
        $this->patch($url, ['action' => 'reject'])->assertRedirect();
        $this->get(route('catalogue.show', $version))->assertNotFound();
        $this->actingAs($this->source->creator)->patch($url, ['action' => 'submit'])->assertStatus(409);
        $this->post($save, $revision)->assertRedirect();
        $this->assertSame(2, $version->item->versions()->count());
    }

    public function test_media_are_independent_and_missing_images_roll_back_import(): void
    {
        $png = fn () => UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
        $this->question = app(ManageQuestions::class)->save($this->source->creator, $this->source, null, [
            'prompt' => 'Which image?', 'answer_type' => 'multiple_choice', 'options' => [null, 'Other'],
            'correct_option' => 0, 'question_images' => [$png()], 'option_images' => [$png()],
            'answer_mode' => 'buzzer', 'buzzer_delivery' => 'phone',
        ]);
        $version = $this->save();
        $image = $version->media->where('kind', 'option')->sole();
        $url = route('catalogue.media', [$version, $image]);
        $this->assertNotSame($image->path, $this->question->options->first()->image_path);
        $this->get($url)->assertOk();
        $this->actingAs($this->target->creator)->get($url)->assertNotFound();
        $this->publish($version);
        $this->actingAs($this->target->creator)->get($url)->assertOk();
        $this->get(route('catalogue.show', $version))->assertOk()->assertSee('Correct answer');
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $this->target->id])->assertRedirect();
        $copy = $this->target->questions()->sole();
        $this->assertNotSame($image->path, $copy->options[0]->image_path);
        $this->assertTrue($copy->options[0]->is_correct);
        $this->assertSame('phone', $copy->buzzer_delivery);
        $this->assertSame(1, $copy->images->count());
        $other = TriviaEvent::factory()->create(['created_by' => $this->target->created_by]);
        $disk = Storage::disk(QuestionMedia::DISK);
        $disk->put($image->path, 'damaged image');
        $before = $disk->allFiles();
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $other->id])->assertSessionHasErrors('image');
        $this->assertSame($before, $disk->allFiles());
        $disk->delete($image->path);
        $before = $disk->allFiles();
        $this->post(route('catalogue.import', $version), ['destination_event_id' => $other->id])->assertSessionHasErrors('question_ids');
        $this->assertSame($before, $disk->allFiles());
        $this->assertSame(0, $other->questions()->count());
        $disk->assertExists($copy->options[0]->image_path);
    }
}
