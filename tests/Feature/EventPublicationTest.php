<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventPublicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(QuestionMedia::DISK);
        $this->withoutVite();
    }

    private function settings(array $overrides = []): array
    {
        return array_replace([
            'visibility' => 'public',
            'payment_required' => '0',
            'password_required' => '0',
            'participation_mode' => 'individual',
            'answer_mode' => 'buzzer',
            'correct_points' => '10',
            'incorrect_penalty' => '20',
            'question_time_limit_seconds' => '30',
        ], $overrides);
    }

    private function question(TriviaEvent $event, array $overrides = []): void
    {
        $this->post(route('events.questions.store', $event), array_replace([
            'prompt' => 'What is the answer?',
            'answer_type' => 'text',
            'exact_answer' => 'SECRET-EXACT-ANSWER-91827',
        ], $overrides))->assertRedirect();
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
    }

    public function test_empty_event_is_blocked_then_publication_locks_editing_until_draft(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $review = route('events.publication.review', $event);
        $change = route('events.publication.change', $event);
        $this->get($review)->assertOk()->assertSee('Add at least one question before publishing.');
        $this->get(route('events.preview', $event))->assertOk()->assertSee('Add a question');
        $this->patch($change, ['action' => 'publish'])->assertSessionHasErrors('publication');
        $this->assertSame(EventState::Draft, $event->fresh()->state);
        $this->assertNull($event->fresh()->published_at);

        $this->patch(route('events.settings.update', $event), $this->settings([
            'password_required' => '1',
            'password' => 'free-event-password',
        ]))->assertRedirect();
        $this->question($event);
        $question = $event->questions()->sole();
        $this->get($review)->assertOk()->assertSee('All configuration checks passed.');
        $this->patch($change, ['action' => 'publish'])->assertRedirect($review);
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
        $this->assertNotNull($event->fresh()->published_at);
        $this->assertTrue($event->fresh()->admissionRules()->passwordRequired);
        $this->assertFalse($event->fresh()->admissionRules()->paymentRequired);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.published', 'trivia_event_id' => $event->id]);

        $this->patch($change, ['action' => 'publish'])->assertStatus(422);
        $this->patch(route('events.update', $event), ['name' => 'New name'])->assertStatus(422);
        $this->patch(route('events.settings.update', $event), $this->settings())->assertStatus(422);
        $this->post(route('events.questions.store', $event), ['prompt' => 'Another', 'answer_type' => 'text', 'exact_answer' => 'Answer'])->assertStatus(422);
        $this->delete(route('events.questions.destroy', [$event, $question]))->assertStatus(422);
        $this->patch(route('events.questions.move', [$event, $question]), ['position' => 1])->assertStatus(422);
        $this->post(route('events.question-categories.store', $event), ['name' => 'Locked'])->assertStatus(422);
        $this->post(route('events.questions.copy', $event), [
            'destination_event_id' => $event->id,
            'question_ids' => [$question->id],
        ])->assertStatus(422);

        $this->patch($change, ['action' => 'return_to_draft'])->assertRedirect($review);
        $this->assertSame(EventState::Draft, $event->fresh()->state);
        $this->assertNull($event->fresh()->published_at);
        $this->patch(route('events.update', $event), ['name' => 'Edited event'])->assertRedirect();
        $this->patch($change, ['action' => 'publish'])->assertRedirect($review);
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.returned_to_draft', 'trivia_event_id' => $event->id]);
    }

    public function test_paid_draft_requires_valid_price_and_currency_before_publication(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $this->question($event);
        $settings = route('events.settings.update', $event);
        $publication = route('events.publication.change', $event);
        $this->patch($settings, $this->settings(['payment_required' => '1']))->assertRedirect();
        $this->patch($publication, ['action' => 'publish'])->assertSessionHasErrors('publication');
        $this->patch($settings, $this->settings(['payment_required' => '1', 'admission_price' => '0.00', 'admission_currency' => 'CAD']))->assertSessionHasErrors('admission_price');
        $this->patch($settings, $this->settings(['payment_required' => '1', 'admission_price' => '12.345', 'admission_currency' => 'CAD']))->assertSessionHasErrors('admission_price');
        $this->patch($settings, $this->settings(['payment_required' => '1', 'admission_price' => '12.34', 'admission_currency' => 'ZZZ']))->assertSessionHasErrors('admission_currency');
        $this->patch($settings, $this->settings([
            'payment_required' => '1',
            'admission_price' => '12.34',
            'admission_currency' => 'CAD',
            'password_required' => '1',
            'password' => 'paid-event-password',
        ]))->assertRedirect();
        $this->assertSame(1234, $event->fresh()->admission_price_minor);
        $this->assertSame('12.34', $event->fresh()->admissionPrice());
        $this->assertSame('CAD', $event->fresh()->admission_currency);
        $this->get(route('events.publication.review', $event))->assertOk()->assertSee('CAD 12.34');
        $this->patch($publication, ['action' => 'publish'])->assertRedirect();
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
        $this->patch($publication, ['action' => 'return_to_draft'])->assertRedirect();
        $this->patch($settings, $this->settings(['admission_price' => '12.34', 'admission_currency' => 'CAD']))->assertRedirect();
        $this->assertNull($event->fresh()->admission_price_minor);
        $this->assertNull($event->fresh()->admission_currency);
    }

    public function test_preview_is_ordered_and_never_receives_answer_keys(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $this->question($event);
        $this->question($event, [
            'prompt' => 'Which picture?',
            'answer_type' => 'multiple_choice',
            'options' => ['Choice A', 'Choice B'],
            'correct_option' => '1',
            'question_images' => [$this->png(), $this->png()],
            'option_images' => [1 => $this->png()],
            'time_limit_seconds' => 42,
        ]);
        $this->question($event, ['prompt' => 'Numeric question', 'answer_type' => 'number', 'exact_answer' => '987654321']);
        $this->question($event, ['prompt' => 'Date question', 'answer_type' => 'date', 'exact_answer' => '1999-12-31']);
        $url = route('events.preview', $event);
        $this->get($url)->assertOk()
            ->assertSee('Question 1 of 4')->assertSee('What is the answer?')
            ->assertDontSee('SECRET-EXACT-ANSWER-91827')
            ->assertViewHas('preview', fn (array $preview): bool => ! array_key_exists('exact_answer', $preview));
        $question = $event->questions()->orderBy('position')->get()[1];
        $this->get($url.'?page=2')->assertOk()
            ->assertSee('Question 2 of 4')->assertSee('42 seconds')
            ->assertSee('Choice A')->assertSee('Choice B')
            ->assertSee(route('events.questions.images.show', [$event, $question, $question->images[0]]))
            ->assertSee(route('events.questions.options.image', [$event, $question, $question->options[1]]))
            ->assertViewHas('preview', fn (array $preview): bool => count($preview['images']) === 2
                && array_keys($preview['options'][0]) === ['label', 'image_url']
                && array_keys($preview['options'][1]) === ['label', 'image_url'])
            ->assertDontSee('is_correct')->assertDontSee('exact_answer');
        $this->get($url.'?page=3')->assertOk()->assertSee('Answer with a number')->assertDontSee('987654321');
        $this->get($url.'?page=4')->assertOk()->assertSee('Answer with a date')->assertDontSee('1999-12-31');
        $this->get($url.'?page=5')->assertNotFound();
    }

    public function test_publication_rechecks_missing_media_and_invalid_saved_questions(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $this->question($event, [
            'answer_type' => 'multiple_choice',
            'options' => ['One', 'Two'],
            'correct_option' => '0',
            'question_images' => [$this->png()],
            'option_images' => [0 => $this->png()],
        ]);
        $question = $event->questions()->sole();
        $review = route('events.publication.review', $event);
        $change = route('events.publication.change', $event);
        $this->get($review)->assertOk()->assertSee('All configuration checks passed.');
        $path = $question->images->first()->path;
        $bytes = Storage::disk(QuestionMedia::DISK)->get($path);
        Storage::disk(QuestionMedia::DISK)->delete($path);
        DB::table('question_options')->where('trivia_question_id', $question->id)->update(['is_correct' => false]);
        $this->get($review)->assertOk()->assertSee('Question image 1 is missing or invalid.')->assertSee('Select exactly one correct option.');
        $this->patch($change, ['action' => 'publish'])->assertSessionHasErrors('publication');
        $this->assertSame(EventState::Draft, $event->fresh()->state);
        $this->assertDatabaseMissing('audit_entries', ['action' => 'event.published', 'trivia_event_id' => $event->id]);
        Storage::disk(QuestionMedia::DISK)->put($path, $bytes);
        DB::table('question_options')->where('id', $question->options->first()->id)->update(['is_correct' => true]);
        $this->patch($change, ['action' => 'publish'])->assertRedirect();
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
    }

    public function test_scope_confirmation_and_terminal_cancellation(): void
    {
        $event = TriviaEvent::factory()->create();
        $cohost = User::factory()->create();
        $owner = User::factory()->owner()->create();
        $url = route('events.publication.change', $event);
        $this->actingAs($event->creator);
        $this->question($event);
        $this->actingAs($cohost)->get(route('events.preview', $event))->assertForbidden();
        $this->get(route('events.publication.review', $event))->assertForbidden();
        $this->patch($url, ['action' => 'publish'])->assertForbidden();
        $event->hosts()->attach($cohost);
        $this->get(route('events.preview', $event))->assertOk();
        $this->patch($url, ['action' => 'live'])->assertSessionHasErrors('action');
        $this->patch($url, ['action' => 'publish'])->assertRedirect();
        $event->hosts()->detach($cohost);
        $this->patch($url, ['action' => 'return_to_draft'])->assertForbidden();

        $this->actingAs($owner)->patch($url, ['action' => 'cancel'])->assertSessionHasErrors('confirm_cancellation');
        $this->patch($url, ['action' => 'cancel', 'confirm_cancellation' => '1'])->assertRedirect();
        $this->assertSame(EventState::Cancelled, $event->fresh()->state);
        $this->assertNotNull($event->fresh()->published_at);
        $this->assertSame(1, $event->questions()->count());
        $this->patch($url, ['action' => 'return_to_draft'])->assertStatus(422);
        $this->patch($url, ['action' => 'publish'])->assertStatus(422);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.cancelled', 'trivia_event_id' => $event->id]);
        $draft = TriviaEvent::factory()->create();
        $this->patch(route('events.publication.change', $draft), ['action' => 'cancel', 'confirm_cancellation' => '1'])->assertRedirect();
        $this->assertSame(EventState::Cancelled, $draft->fresh()->state);
        $this->assertNull($draft->fresh()->published_at);
    }
}
