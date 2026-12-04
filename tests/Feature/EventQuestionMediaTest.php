<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventQuestionMediaTest extends TestCase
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

    private function data(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'Which image is correct?',
            'answer_type' => 'multiple_choice',
            'options' => [null, 'Text only', 'Text with image'],
            'correct_option' => '0',
            'option_images' => [0 => $this->png('a.png'), 2 => $this->png('c.png')],
            'question_images' => [$this->png('first.png'), $this->png('second.png')],
        ], $overrides);
    }

    public function test_mixed_options_and_prompt_images_persist_and_are_private(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.questions.store', $event), $this->data())->assertRedirect();
        $question = $event->questions()->sole();
        $options = $question->options;
        $this->assertCount(2, $question->images);
        $this->assertSame([1, 2], $question->images->pluck('position')->all());
        $this->assertNull($options[0]->label);
        $this->assertTrue($options[0]->is_correct);
        $this->assertNull($options[1]->image_path);
        $this->assertNotNull($options[2]->image_path);
        $this->assertArrayNotHasKey('image_path', $options[0]->toArray());
        $image = $question->images->first();
        Storage::disk(QuestionMedia::DISK)->assertExists([$image->path, $options[0]->image_path, $options[2]->image_path]);
        $url = route('events.questions.images.show', [$event, $question, $image]);
        $optionUrl = route('events.questions.options.image', [$event, $question, $options[0]]);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($optionUrl)->assertOk();
        $this->get(route('events.questions.edit', [$event, $question]))->assertOk()->assertSee('Existing question images')->assertSee('Remove existing image');
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get($url)->assertForbidden();
        $this->get($optionUrl)->assertForbidden();
        $event->hosts()->attach($outsider);
        $this->get($url)->assertOk();
        $event->hosts()->detach($outsider);
        $this->get($url)->assertForbidden();
    }

    public function test_edit_retains_replaces_and_removes_option_images(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.questions.store', $event), $this->data())->assertRedirect();
        $question = $event->questions()->sole();
        $old = $question->options;
        $oldPaths = [$old[0]->image_path, $old[2]->image_path];
        $url = route('events.questions.update', [$event, $question]);
        $this->patch($url, [
            'prompt' => 'Edited prompt',
            'answer_type' => 'multiple_choice',
            'options' => [null, 'Text only edited', 'Text with image'],
            'correct_option' => '0',
            'option_ids' => $old->pluck('id')->all(),
        ])->assertRedirect();
        $question = $question->fresh();
        $this->assertSame($oldPaths[0], $question->options[0]->image_path);
        $this->assertSame($oldPaths[1], $question->options[2]->image_path);
        $this->assertCount(2, $question->images);
        $this->patch($url, [
            'prompt' => 'Edited prompt',
            'answer_type' => 'multiple_choice',
            'options' => [null, 'Text only edited', 'Text without image'],
            'correct_option' => '0',
            'option_ids' => $question->options->pluck('id')->all(),
            'option_images' => [0 => $this->png('replacement.png')],
            'remove_option_images' => [2 => '1'],
        ])->assertRedirect();
        $question = $question->fresh();
        $newPath = $question->options[0]->image_path;
        $this->assertNotSame($oldPaths[0], $newPath);
        $this->assertNull($question->options[2]->image_path);
        Storage::disk(QuestionMedia::DISK)->assertMissing($oldPaths);
        Storage::disk(QuestionMedia::DISK)->assertExists($newPath);
        $this->patch($url, ['prompt' => 'Text question', 'answer_type' => 'text', 'exact_answer' => 'Answer'])->assertRedirect();
        Storage::disk(QuestionMedia::DISK)->assertMissing($newPath);
        $this->assertCount(0, $question->fresh()->options);
        $this->assertCount(2, $question->fresh()->images);
    }

    public function test_prompt_images_can_be_ordered_removed_and_appended(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.questions.store', $event), $this->data())->assertRedirect();
        $question = $event->questions()->sole();
        [$first, $second] = $question->images->all();
        $this->patch(route('events.questions.images.move', [$event, $question, $second]), ['direction' => 'up'])->assertRedirect();
        $this->assertSame([$second->id, $first->id], $question->fresh()->images->pluck('id')->all());
        $this->delete(route('events.questions.images.destroy', [$event, $question, $second]))->assertRedirect();
        Storage::disk(QuestionMedia::DISK)->assertMissing($second->path);
        $question = $question->fresh();
        $this->patch(route('events.questions.update', [$event, $question]), [
            'prompt' => $question->prompt,
            'answer_type' => 'multiple_choice',
            'options' => $question->options->pluck('label')->all(),
            'correct_option' => '0',
            'option_ids' => $question->options->pluck('id')->all(),
            'question_images' => [$this->png('third.png')],
        ])->assertRedirect();
        $question = $question->fresh();
        $this->assertCount(2, $question->images);
        $this->assertSame($first->id, $question->images[0]->id);
        $paths = [...$question->images->pluck('path')->all(), ...$question->options->pluck('image_path')->filter()->all()];
        $this->delete(route('events.questions.destroy', [$event, $question]))->assertRedirect();
        Storage::disk(QuestionMedia::DISK)->assertMissing($paths);
        $this->assertDatabaseCount('question_images', 0);
    }

    public function test_invalid_uploads_options_and_scope_are_rejected_before_writing(): void
    {
        $event = TriviaEvent::factory()->create();
        $other = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $url = route('events.questions.store', $event);
        $this->post($url, $this->data(['question_images' => [UploadedFile::fake()->createWithContent('fake.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')]]))->assertSessionHasErrors('question_images.0');
        $this->post($url, $this->data(['question_images' => [$this->png()->size(2049)]]))->assertSessionHasErrors('question_images.0');
        $this->post($url, $this->data(['question_images' => array_map(fn () => $this->png(), range(1, 9))]))->assertSessionHasErrors('question_images');
        $this->post($url, $this->data(['options' => [null, null, 'Other'], 'option_images' => [0 => $this->png(), 1 => $this->png()]]))->assertSessionHasErrors('options');
        $this->post($url, $this->data(['option_images' => [], 'correct_option' => '0']))->assertSessionHasErrors('correct_option');
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
        $this->post($url, $this->data())->assertRedirect();
        $question = $event->questions()->sole();
        $image = $question->images->first();
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('events.questions.images.show', [$other, $question, $image]))->assertNotFound();
        $otherQuestionUrl = route('events.questions.store', $other);
        $this->post($otherQuestionUrl, $this->data(['option_ids' => [$question->options[0]->id]]))->assertSessionHasErrors('options');
        $this->assertDatabaseCount('trivia_questions', 1);
        $event->state = EventState::Scheduled;
        $event->save();
        $this->delete(route('events.questions.images.destroy', [$event, $question, $image]))->assertStatus(422);
        $this->patch(route('events.questions.images.move', [$event, $question, $image]), ['direction' => 'up'])->assertStatus(422);
    }

    public function test_confirmed_purge_removes_referenced_private_files(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.questions.store', $event), $this->data())->assertRedirect();
        $this->assertCount(4, Storage::disk(QuestionMedia::DISK)->allFiles());
        $this->artisan('trivia:purge-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertCount(4, Storage::disk(QuestionMedia::DISK)->allFiles());
        $this->artisan('trivia:purge-users')
            ->expectsConfirmation('Permanently delete every listed record?', 'yes')
            ->assertSuccessful();
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
    }
}
