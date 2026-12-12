<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Scoring\Scoreboard;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;

final class FinalRounds
{
    public function __construct(private readonly Scoreboard $board) {}

    public function freeze(TriviaEvent $event, TriviaQuestion $question, int $position, ?string $difficulty = null): LiveRound
    {
        $round = new LiveRound;
        $round->trivia_event_id = $event->id;
        $round->trivia_question_id = $question->id;
        // Analytics metadata is private. The question snapshot goes to every player.
        $round->catalogue_version_id = $question->catalogue_version_id;
        $round->category_name = $question->category?->name;
        $round->difficulty = $difficulty;
        $round->position = $position;
        $round->state = QuestionState::Pending;
        $round->duration_seconds = $question->timeLimitSeconds();
        $round->is_tiebreaker = $question->is_tiebreaker;
        $round->question_snapshot = [
            'prompt' => $question->prompt,
            'answer_type' => $question->answer_type->value,
            'answer_mode' => $question->answer_mode ?? $event->answer_mode->value,
            'buzzer_delivery' => $question->buzzer_delivery,
            'images' => $question->images->pluck('id')->all(),
            'options' => $question->options->map(fn ($o): array => [
                'id' => $o->id, 'label' => $o->label, 'has_image' => $o->image_path !== null,
            ])->all(),
        ];
        $round->answer_snapshot = [
            'exact_answer' => $question->exact_answer,
            'alternative_answers' => $question->alternative_answers ?? [],
            'correct_option_ids' => $question->options->filter(fn ($o): bool => $o->is_correct)->pluck('id')->all(),
            'correct_points' => $event->correct_points, 'incorrect_penalty' => $event->incorrect_penalty,
        ];
        $round->save();

        return $round;
    }

    public function discard(TriviaEvent $event, LiveRound $round, User $actor): void
    {
        $round->state = QuestionState::Voided;
        $round->remaining_us = $round->remaining_seconds = $round->deadline_at = null;
        $round->save();
        $round->attempts()->whereIn('status', ['speaking', 'timeout', 'answered', 'queued'])->update([
            'status' => 'voided', 'speech_deadline' => null, 'speech_remaining_us' => null,
        ]);
        $this->board->sync($event, $round, $actor);
    }

    /** An incorrect or voided tie-break never changes regular standings. */
    public function advance(TriviaEvent $event, User $actor): void
    {
        if ($event->allow_ties) {
            return;
        }
        $leaders = $this->board->tied($event);
        $active = $event->liveRounds()->whereIn('state', ['open', 'closed'])->first();
        if ($active) {
            if (! $active->is_tiebreaker || collect($leaders)->sort()->values()->all() === collect($active->eligible_ids)->sort()->values()->all()) {
                return;
            }
            // Correcting an earlier result can invalidate the current field.
            $this->discard($event, $active, $actor);
        }
        if (! $leaders || $event->state !== EventState::Live) {
            return;
        }
        $next = $event->liveRounds()->where('is_tiebreaker', true)->where('state', 'pending')->orderBy('position')->first();
        if ($next) {
            $next->eligible_ids = $leaders;
            RoundClock::open($event, $next, $this->board);
        }
    }

    public function extra(TriviaEvent $event, User $actor, string $prompt, string $answer): LiveRound
    {
        abort_unless($this->board->tied($event) && ! $event->liveRounds()->whereIn('state', ['pending', 'open', 'closed'])->exists(), 422, 'Reserve questions are not exhausted.');
        abort_unless(AnswerJudge::valid('text', $answer, []), 422, 'Enter a valid text answer.');
        $question = new TriviaQuestion;
        $question->trivia_event_id = $event->id;
        $question->position = 1 + (int) $event->questions()->max('position');
        $question->prompt = $prompt;
        $question->answer_type = 'text';
        $question->exact_answer = $answer;
        $question->answer_mode = 'direct';
        $question->is_tiebreaker = true;
        $question->save();
        $round = $this->freeze($event, $question->fresh(), 1 + (int) $event->liveRounds()->max('position'));
        $this->advance($event, $actor);

        return $round;
    }
}
