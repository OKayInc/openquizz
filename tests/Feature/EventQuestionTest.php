<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventQuestionTest extends TestCase
{
    use RefreshDatabase;

    private function question(array $overrides = []): array
    {
        return array_replace([
            'prompt' => 'What is the capital of Canada?',
            'answer_type' => 'multiple_choice',
            'options' => ['Toronto', 'Ottawa', '', 'Montreal', null],
            'correct_option' => '1',
        ], $overrides);
    }

    public function test_category_lifecycle_and_question_crud(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->get(route('events.questions.index', $event))->assertOk();
        $this->post(route('events.question-categories.store', $event), ['name' => 'Geography'])->assertRedirect();
        $category = $event->questionCategories()->sole();
        $this->assertTrue(Str::isUuid($category->id));
        $this->post(route('events.question-categories.store', $event), ['name' => 'GEOGRAPHY'])->assertSessionHasErrors('name');
        $this->patch(route('events.question-categories.update', [$event, $category]), ['name' => 'Places'])->assertRedirect();
        $this->assertSame('Places', $category->fresh()->name);
        $this->get(route('events.questions.create', $event))->assertOk();
        $this->post(route('events.questions.store', $event), $this->question(['question_category_id' => $category->id]))->assertRedirect();
        $question = $event->questions()->sole();
        $this->assertTrue(Str::isUuid($question->id));
        $this->assertSame($category->id, $question->question_category_id);
        $this->assertSame(1, $question->position);
        $this->assertSame(['Toronto', 'Ottawa', 'Montreal'], $question->options->pluck('label')->all());
        $this->assertSame([false, true, false], $question->options->pluck('is_correct')->all());
        $this->assertTrue(Str::isUuid($question->options->first()->id));
        $this->assertArrayNotHasKey('is_correct', $question->options->first()->toArray());
        $this->get(route('events.questions.edit', [$event, $question]))->assertOk()->assertSee('Ottawa');
        $this->delete(route('events.question-categories.destroy', [$event, $category]))->assertRedirect();
        $this->assertNull($question->fresh()->question_category_id);
        $this->patch(route('events.questions.update', [$event, $question]), [
            'prompt' => 'Capital of France?',
            'answer_type' => 'text',
            'exact_answer' => 'Paris',
        ])->assertRedirect();
        $question = $question->fresh();
        $this->assertSame('Paris', $question->exact_answer);
        $this->assertArrayNotHasKey('exact_answer', $question->toArray());
        $this->assertCount(0, $question->options);
        $this->assertSame(1, $question->position);
        $this->delete(route('events.questions.destroy', [$event, $question]))->assertRedirect();
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('question_options', 0);
    }

    public function test_exact_types_and_question_specific_rules(): void
    {
        $event = TriviaEvent::factory()->create();
        $url = route('events.questions.store', $event);
        $this->actingAs($event->creator);
        foreach (['text' => 'Paris', 'number' => '-12.500', 'date' => '1867-07-01'] as $type => $answer) {
            $this->post($url, ['prompt' => 'Example '.$type, 'answer_type' => $type, 'exact_answer' => $answer])->assertRedirect();
            $question = $event->questions()->orderByDesc('position')->firstOrFail();
            $this->assertSame($answer, $question->exact_answer);
            $this->assertSame(10, $question->scoreRules()->correctPoints);
            $this->assertSame(20, $question->scoreRules()->incorrectPenalty);
            $this->assertSame(30, $question->timeLimitSeconds());
        }
        $this->post($url, $this->question([
            'answer_mode' => 'direct',
            'time_limit_seconds' => '60',
        ]))->assertRedirect();
        $question = $event->questions()->orderByDesc('position')->firstOrFail();
        $this->assertSame(4, $question->position);
        $this->assertSame('direct', $question->answer_mode);
        $this->assertSame(10, $question->scoreRules()->correctPoints);
        $this->assertSame(20, $question->scoreRules()->incorrectPenalty);
        $this->assertSame(60, $question->timeLimitSeconds());
        $this->patch(route('events.questions.update', [$event, $question]), $this->question())->assertRedirect();
        $question = $question->fresh();
        $this->assertNull($question->correct_points);
        $this->assertSame(10, $question->scoreRules()->correctPoints);
        $this->assertSame(30, $question->timeLimitSeconds());
    }

    public function test_text_alternatives_reserve_status_and_publication_rules(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create()->fresh();
        $this->actingAs($event->creator);
        $url = route('events.questions.store', $event);
        $input = ['prompt' => 'Country?', 'answer_type' => 'text', 'exact_answer' => 'United States', 'is_tiebreaker' => 1];
        $this->postJson($url, $input + ['alternative_answers' => ['---']])->assertJsonValidationErrors('alternative_answers');
        $this->postJson($url, $input + ['answer_mode' => 'wrong', 'buzzer_delivery' => 'error'])
            ->assertJsonValidationErrors(['answer_mode', 'buzzer_delivery']);
        $this->post($url, $input + ['alternative_answers' => "USA\r\n\n United States of America \n0"])->assertSessionHasNoErrors();
        $question = $event->questions()->sole();
        $this->assertSame(['USA', 'United States of America', '0'], $question->alternative_answers);
        $this->assertArrayNotHasKey('alternative_answers', $question->toArray());
        $this->assertNull($question->answer_mode);
        $this->assertTrue($question->is_tiebreaker);
        $this->get(route('events.questions.edit', [$event, $question]))->assertOk()->assertSee('USA');
        $this->get(route('events.publication.review', $event))->assertSee('Add at least one regular question');
        $this->patch(route('events.questions.update', [$event, $question]), [
            'prompt' => 'Half?', 'answer_type' => 'number', 'exact_answer' => '0,5', 'alternative_answers' => 'Ignore me',
        ])->assertSessionHasNoErrors();
        $this->assertNull($question->fresh()->alternative_answers);
        $this->get(route('events.publication.review', $event))->assertSee('All configuration checks passed.');
    }

    public function test_invalid_answers_and_overrides_do_not_write(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator);
        $url = route('events.questions.store', $event);
        $this->post($url, $this->question(['options' => ['One', ''], 'correct_option' => '0']))->assertSessionHasErrors('options');
        $this->post($url, $this->question(['options' => ['One', 'One'], 'correct_option' => '0']))->assertSessionHasErrors('options');
        $this->post($url, $this->question(['correct_option' => '2']))->assertSessionHasErrors('correct_option');
        $this->post($url, $this->question(['correct_option' => null]))->assertSessionHasErrors('correct_option');
        $this->post($url, $this->question(['correct_points' => 10, 'incorrect_penalty' => 10]))->assertSessionHasErrors('incorrect_penalty');
        $this->post($url, $this->question(['correct_points' => 10]))->assertSessionHasErrors('correct_points');
        $this->post($url, $this->question(['correct_points' => 15, 'incorrect_penalty' => 35]))->assertSessionHasErrors(['correct_points', 'incorrect_penalty']);
        $this->post($url, $this->question(['time_limit_seconds' => 0]))->assertSessionHasErrors('time_limit_seconds');
        $this->post($url, ['prompt' => 'Number?', 'answer_type' => 'number', 'exact_answer' => '12 kg'])->assertSessionHasErrors('exact_answer');
        $this->post($url, ['prompt' => 'Date?', 'answer_type' => 'date', 'exact_answer' => '2027-02-29'])->assertSessionHasErrors('exact_answer');
        $this->post($url, ['prompt' => 'Word?', 'answer_type' => 'text'])->assertSessionHasErrors('exact_answer');
        $this->assertDatabaseCount('trivia_questions', 0);
    }

    public function test_event_isolation_host_revocation_and_draft_lock(): void
    {
        $this->withoutVite();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $owner = User::factory()->owner()->create();
        $event = TriviaEvent::factory()->create(['created_by' => $a->id]);
        $other = TriviaEvent::factory()->create(['created_by' => $b->id]);
        $this->actingAs($b)->post(route('events.question-categories.store', $other), ['name' => 'Private'])->assertRedirect();
        $category = $other->questionCategories()->sole();
        $this->post(route('events.questions.store', $other), $this->question())->assertRedirect();
        $otherQuestion = $other->questions()->sole();

        $this->actingAs($a)->get(route('events.questions.index', $other))->assertForbidden();
        $this->post(route('events.questions.store', $event), $this->question(['question_category_id' => $category->id]))->assertSessionHasErrors('question_category_id');
        $this->get(route('events.questions.edit', [$event, $otherQuestion]))->assertNotFound();
        $this->patch(route('events.questions.update', [$event, $otherQuestion]), $this->question())->assertNotFound();
        $this->delete(route('events.question-categories.destroy', [$event, $category]))->assertNotFound();

        $event->hosts()->attach($b);
        $this->actingAs($b)->post(route('events.questions.store', $event), $this->question())->assertRedirect();
        $question = $event->questions()->sole();
        $event->hosts()->detach($b);
        $this->patch(route('events.questions.update', [$event, $question]), $this->question())->assertForbidden();
        $this->actingAs($owner)->get(route('events.questions.edit', [$event, $question]))->assertOk();
        $event->state = EventState::Scheduled;
        $event->save();
        $this->get(route('events.questions.index', $event))->assertOk()->assertDontSee('Add question');
        $this->get(route('events.questions.edit', [$event, $question]))->assertStatus(422);
        $this->post(route('events.questions.store', $event), $this->question())->assertStatus(422);
        $this->delete(route('events.questions.destroy', [$event, $question]))->assertStatus(422);
        $this->post(route('events.question-categories.store', $event), ['name' => 'New'])->assertStatus(422);
        $this->assertDatabaseCount('trivia_questions', 2);
    }

    public function test_purge_lists_and_removes_question_records(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.question-categories.store', $event), ['name' => 'Trivia'])->assertRedirect();
        $this->post(route('events.questions.store', $event), $this->question())->assertRedirect();
        $this->artisan('trivia:purge-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(1, TriviaQuestion::count());
        $this->artisan('trivia:purge-users')
            ->expectsConfirmation('Permanently delete every listed record?', 'yes')
            ->assertSuccessful();
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('question_categories', 0);
        $this->assertDatabaseCount('question_options', 0);
    }
}
