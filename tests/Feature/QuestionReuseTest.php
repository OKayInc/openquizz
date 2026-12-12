<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\QuestionMedia;
use App\Domain\Questions\ReuseQuestions;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuestionReuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(QuestionMedia::DISK);
    }

    private function png(string $name = 'image.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
    }

    private function createText(TriviaEvent $event, string $prompt, array $overrides = []): void
    {
        $this->post(route('events.questions.store', $event), array_replace([
            'prompt' => $prompt,
            'answer_type' => 'text',
            'exact_answer' => 'Answer',
        ], $overrides))->assertRedirect();
    }

    private function createMedia(TriviaEvent $event, array $overrides = []): void
    {
        $this->post(route('events.questions.store', $event), array_replace([
            'prompt' => 'Which picture?',
            'answer_type' => 'multiple_choice',
            'options' => [null, 'Other'],
            'correct_option' => '0',
            'option_images' => [0 => $this->png()],
            'question_images' => [$this->png('first.png'), $this->png('second.png')],
            'answer_mode' => 'buzzer',
            'buzzer_delivery' => 'phone',
            'time_limit_seconds' => 60,
        ], $overrides))->assertRedirect();
    }

    public function test_duplicate_with_media_creates_independent_records_and_files(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $this->post(route('events.question-categories.store', $event), ['name' => 'Geography'])->assertRedirect();
        $category = $event->questionCategories()->sole();
        $this->createMedia($event, ['question_category_id' => $category->id]);
        $original = $event->questions()->sole()->load(['images', 'options']);
        $this->get(route('events.questions.index', $event))->assertOk()->assertSee('Duplicate')->assertSee('Copy selected');
        $this->post(route('events.questions.copy', $event), [
            'destination_event_id' => $event->id,
            'question_ids' => [$original->id],
        ])->assertRedirect(route('events.questions.index', $event));

        $copy = $event->questions()->orderByDesc('position')->firstOrFail();
        $this->assertNotSame($original->id, $copy->id);
        $this->assertTrue(Str::isUuid($copy->id));
        $this->assertSame($category->id, $copy->question_category_id);
        $this->assertSame($original->prompt, $copy->prompt);
        $this->assertSame(2, $copy->position);
        $this->assertSame('buzzer', $copy->answer_mode);
        $this->assertSame('phone', $copy->buzzer_delivery);
        $this->assertSame(10, $copy->scoreRules()->correctPoints);
        $this->assertSame(20, $copy->scoreRules()->incorrectPenalty);
        $this->assertSame(60, $copy->timeLimitSeconds());
        $this->assertTrue($copy->options[0]->is_correct);
        $this->assertNull($copy->options[0]->label);
        $this->assertFalse($copy->options[1]->is_correct);
        $this->assertNotSame($original->options[0]->id, $copy->options[0]->id);
        $this->assertNotSame($original->options[0]->image_path, $copy->options[0]->image_path);
        $this->assertSame($original->options[0]->image_sha256, $copy->options[0]->image_sha256);
        $this->assertSame([1, 2], $copy->images->pluck('position')->all());
        foreach ($copy->images as $index => $image) {
            $sourceImage = $original->images[$index];
            $this->assertNotSame($sourceImage->id, $image->id);
            $this->assertNotSame($sourceImage->path, $image->path);
            $this->assertSame(Storage::disk(QuestionMedia::DISK)->get($sourceImage->path), Storage::disk(QuestionMedia::DISK)->get($image->path));
        }

        $originalPaths = [...$original->images->pluck('path')->all(), $original->options[0]->image_path];
        $copyPaths = [...$copy->images->pluck('path')->all(), $copy->options[0]->image_path];
        $this->delete(route('events.questions.destroy', [$event, $copy]))->assertRedirect();
        Storage::disk(QuestionMedia::DISK)->assertMissing($copyPaths);
        Storage::disk(QuestionMedia::DISK)->assertExists($originalPaths);
        $this->assertSame($original->id, $event->questions()->sole()->id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'questions.question_copied', 'trivia_event_id' => $event->id]);
    }

    public function test_cross_event_batch_uses_source_order_categories_and_destination_defaults(): void
    {
        $owner = User::factory()->create();
        $source = TriviaEvent::factory()->create(['created_by' => $owner->id]);
        $destination = TriviaEvent::factory()->create(['created_by' => $owner->id]);
        $destination->correct_points = 25;
        $destination->incorrect_penalty = 50;
        $destination->question_time_limit_seconds = 90;
        $destination->save();
        $this->actingAs($owner);
        $this->post(route('events.question-categories.store', $source), ['name' => 'Geography'])->assertRedirect();
        $this->post(route('events.question-categories.store', $source), ['name' => 'History'])->assertRedirect();
        $this->post(route('events.question-categories.store', $destination), ['name' => 'GEOGRAPHY'])->assertRedirect();
        $geography = $source->questionCategories()->where('name', 'Geography')->sole();
        $history = $source->questionCategories()->where('name', 'History')->sole();
        $targetGeography = $destination->questionCategories()->sole();

        $this->createText($source, 'First', ['question_category_id' => $geography->id, 'answer_type' => 'date', 'exact_answer' => '1867-07-01']);
        $this->createText($source, 'Second', [
            'question_category_id' => $history->id,
            'answer_type' => 'number',
            'exact_answer' => '-12.5',
            'answer_mode' => 'direct',
            'time_limit_seconds' => 40,
        ]);
        $source->questions()->where('position', 2)->update(['correct_points' => 11, 'incorrect_penalty' => 22]); // Legacy M2 overrides.
        $this->createText($source, 'Third', ['alternative_answers' => ['Another'], 'is_tiebreaker' => 1]);
        $this->createText($destination, 'Already there');
        $sourceIds = $source->questions()->orderBy('position')->pluck('id')->all();
        $source->state = EventState::Scheduled;
        $source->save();
        $this->post(route('events.questions.copy', $source), [
            'destination_event_id' => $destination->id,
            'question_ids' => array_reverse($sourceIds),
        ])->assertRedirect(route('events.questions.index', $destination));

        $copies = $destination->questions()->orderBy('position')->get();
        $this->assertSame(['Already there', 'First', 'Second', 'Third'], $copies->pluck('prompt')->all());
        $this->assertSame($targetGeography->id, $copies[1]->question_category_id);
        $this->assertSame('1867-07-01', $copies[1]->exact_answer);
        $this->assertSame('date', $copies[1]->answer_type->value);
        $this->assertNull($copies[1]->correct_points);
        $this->assertSame(25, $copies[1]->scoreRules()->correctPoints);
        $this->assertSame(50, $copies[1]->scoreRules()->incorrectPenalty);
        $this->assertSame(90, $copies[1]->timeLimitSeconds());
        $this->assertSame('History', $copies[2]->category->name);
        $this->assertNotSame($history->id, $copies[2]->question_category_id);
        $this->assertSame('-12.5', $copies[2]->exact_answer);
        $this->assertSame('direct', $copies[2]->answer_mode);
        $this->assertNull($copies[2]->correct_points);
        $this->assertSame(25, $copies[2]->scoreRules()->correctPoints);
        $this->assertSame(50, $copies[2]->scoreRules()->incorrectPenalty);
        $this->assertTrue($copies[3]->is_tiebreaker);
        $this->assertSame(['Another'], $copies[3]->alternative_answers);
        $this->assertSame(40, $copies[2]->timeLimitSeconds());
        $this->assertNull($copies[3]->question_category_id);
        $this->assertSame(3, $source->questions()->count());
        $this->assertSame(2, $destination->questionCategories()->count());

        $this->patch(route('events.questions.update', [$destination, $copies[1]]), [
            'prompt' => 'Changed copy',
            'answer_type' => 'text',
            'exact_answer' => 'Different answer',
        ])->assertRedirect();
        $this->assertSame('First', $source->questions()->findOrFail($sourceIds[0])->prompt);
        $this->assertSame('1867-07-01', $source->questions()->findOrFail($sourceIds[0])->exact_answer);
    }

    public function test_copy_permissions_and_invalid_selections(): void
    {
        $this->withoutVite();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $owner = User::factory()->owner()->create();
        $source = TriviaEvent::factory()->create(['created_by' => $a->id]);
        $destination = TriviaEvent::factory()->create(['created_by' => $b->id, 'name' => 'Secret destination']);
        $this->actingAs($a);
        $this->createText($source, 'Source question');
        $question = $source->questions()->sole();
        $this->actingAs($b);
        $this->createText($destination, 'Destination question');
        $otherQuestion = $destination->questions()->sole();
        $data = ['destination_event_id' => $destination->id, 'question_ids' => [$question->id]];
        $url = route('events.questions.copy', $source);

        $this->post($url, $data)->assertForbidden();
        $this->actingAs($a)->get(route('events.questions.index', $source))->assertOk()->assertDontSee('Secret destination');
        $this->post($url, $data)->assertForbidden();
        $destination->hosts()->attach($a);
        $this->get(route('events.questions.index', $source))->assertOk()->assertSee('Secret destination');
        $this->post($url, array_replace($data, ['question_ids' => [$otherQuestion->id]]))->assertSessionHasErrors('question_ids');
        $this->post($url, array_replace($data, ['question_ids' => [$question->id, $question->id]]))->assertSessionHasErrors('question_ids.0');
        $this->post($url, array_replace($data, ['question_ids' => array_map(fn () => (string) Str::uuid(), range(1, ReuseQuestions::MAX_COPY_BATCH + 1))]))->assertSessionHasErrors('question_ids');
        $this->post($url, $data)->assertRedirect();
        $destination->hosts()->detach($a);
        $this->post($url, $data)->assertForbidden();
        $this->actingAs($owner)->post($url, $data)->assertRedirect();
        $destination->state = EventState::Scheduled;
        $destination->save();
        $this->post($url, $data)->assertStatus(422);
        $this->assertSame(3, $destination->questions()->count());
    }

    public function test_missing_media_rolls_back_entire_batch_and_cleans_new_files(): void
    {
        $actor = User::factory()->create();
        $source = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $destination = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $this->actingAs($actor);
        $this->post(route('events.question-categories.store', $source), ['name' => 'Pictures'])->assertRedirect();
        $category = $source->questionCategories()->sole();
        $this->createText($source, 'First', ['question_category_id' => $category->id]);
        $this->createMedia($source, ['question_category_id' => $category->id]);
        $mediaQuestion = $source->questions()->orderByDesc('position')->firstOrFail();
        Storage::disk(QuestionMedia::DISK)->delete($mediaQuestion->images[1]->path);
        $before = Storage::disk(QuestionMedia::DISK)->allFiles();

        $this->post(route('events.questions.copy', $source), [
            'destination_event_id' => $destination->id,
            'question_ids' => $source->questions()->pluck('id')->all(),
        ])->assertSessionHasErrors('question_ids');
        $this->assertSame(0, $destination->questions()->count());
        $this->assertSame(0, $destination->questionCategories()->count());
        $this->assertSame(2, $source->questions()->count());
        $this->assertSame($before, Storage::disk(QuestionMedia::DISK)->allFiles());
        $this->assertDatabaseMissing('audit_entries', ['action' => 'questions.question_copied', 'trivia_event_id' => $destination->id]);
    }

    public function test_move_questions_across_gaps_and_reject_invalid_or_non_draft_moves(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        foreach (['A', 'B', 'C', 'D'] as $prompt) {
            $this->createText($event, $prompt);
        }
        [$a, $b, $c, $d] = $event->questions()->orderBy('position')->get()->all();
        $this->delete(route('events.questions.destroy', [$event, $b]))->assertRedirect();
        $this->patch(route('events.questions.move', [$event, $d]), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['A', 'D', 'C'], $event->questions()->orderBy('position')->pluck('prompt')->all());
        $this->patch(route('events.questions.move', [$event, $a]), ['position' => 3])->assertRedirect();
        $this->assertSame(['D', 'C', 'A'], $event->questions()->orderBy('position')->pluck('prompt')->all());
        $this->patch(route('events.questions.move', [$event, $a]), ['position' => 1])->assertRedirect();
        $this->assertSame(['A', 'D', 'C'], $event->questions()->orderBy('position')->pluck('prompt')->all());
        $this->patch(route('events.questions.move', [$event, $a]), ['direction' => 'down'])->assertRedirect();
        $this->assertSame(['D', 'A', 'C'], $event->questions()->orderBy('position')->pluck('prompt')->all());
        $this->patch(route('events.questions.move', [$event, $d]), ['direction' => 'up'])->assertRedirect();
        $this->patch(route('events.questions.move', [$event, $a]), ['position' => 4])->assertSessionHasErrors('position');
        $this->patch(route('events.questions.move', [$event, $a]), ['direction' => 'up', 'position' => 1])->assertSessionHasErrors('direction');
        $this->assertSame([1, 3, 4], $event->questions()->orderBy('position')->pluck('position')->all());
        $other = TriviaEvent::factory()->create(['created_by' => $event->created_by]);
        $this->patch(route('events.questions.move', [$other, $c]), ['direction' => 'up'])->assertNotFound();
        $this->actingAs(User::factory()->create())->patch(route('events.questions.move', [$event, $a]), ['position' => 1])->assertForbidden();
        $event->state = EventState::Scheduled;
        $event->save();
        $this->actingAs($event->creator)->get(route('events.questions.index', $event))->assertOk()->assertDontSee('Move earlier');
        $this->patch(route('events.questions.move', [$event, $a]), ['position' => 1])->assertStatus(422);
        $this->assertSame(['D', 'A', 'C'], $event->questions()->orderBy('position')->pluck('prompt')->all());
    }

    public function test_move_to_another_page_redirects_to_new_position(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        for ($i = 1; $i <= 31; $i++) {
            $this->createText($event, 'Question '.$i);
        }
        $question = $event->questions()->orderBy('position')->firstOrFail();
        $this->patch(route('events.questions.move', [$event, $question]), ['position' => 31])
            ->assertRedirect(route('events.questions.index', [$event, 'page' => 2]));
        $this->assertSame($question->id, $event->questions()->orderByDesc('position')->firstOrFail()->id);
    }
}
