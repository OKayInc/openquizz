<?php

namespace App\Domain\Questions;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Identity\AuditLog;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ReuseQuestions
{
    public const MAX_COPY_BATCH = 10;

    public function copy(User $actor, TriviaEvent $source, array $input): TriviaEvent
    {
        $data = Validator::make($input, [
            'destination_event_id' => ['required', 'uuid'],
            'question_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_COPY_BATCH],
            'question_ids.*' => ['required', 'uuid', 'distinct'],
        ])->validate();

        $written = [];

        try {
            return DB::transaction(function () use ($actor, $source, $data, &$written): TriviaEvent {
                // Acquire both event locks in stable order, including same-event copies.
                $events = TriviaEvent::query()
                    ->whereIn('id', [$source->id, $data['destination_event_id']])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $source = $events->get($source->id);
                $destination = $events->get($data['destination_event_id']);
                abort_if($source === null || $destination === null, 404);
                $actor = $actor->fresh();
                PlayRules::authorizeHost($actor, $source);
                Gate::forUser($actor)->authorize('manage', $destination);
                abort_unless($destination->state === EventState::Draft, 422);

                // Fetch from the source relation, never by an unrestricted question ID.
                $questions = $source->questions()->whereIn('id', $data['question_ids'])
                    ->with(['options', 'images'])->orderBy('position')->get();
                if ($questions->count() !== count($data['question_ids'])) {
                    throw ValidationException::withMessages(['question_ids' => 'One or more selected questions are not in this event. Reload the question bank.']);
                }

                $position = (int) $destination->questions()->max('position');
                foreach ($questions as $question) {
                    $categoryId = null;
                    if ($question->question_category_id !== null) {
                        $category = $source->questionCategories()->findOrFail($question->question_category_id);
                        $categoryId = $destination->questionCategories()->firstOrCreate(
                            ['name_key' => $category->name_key],
                            ['name' => $category->name],
                        )->id;
                    }

                    $copy = $destination->questions()->make([
                        'question_category_id' => $categoryId,
                        'prompt' => $question->prompt,
                        'answer_type' => $question->answer_type,
                        'exact_answer' => $question->exact_answer,
                        'answer_mode' => $question->answer_mode,
                        'buzzer_delivery' => $question->buzzer_delivery,
                        'alternative_answers' => $question->alternative_answers,
                        'is_tiebreaker' => $question->is_tiebreaker,
                        'time_limit_seconds' => $question->time_limit_seconds,
                        ...QuestionClassification::values($question),
                    ]);
                    $copy->catalogue_version_id = $question->catalogue_version_id;
                    $copy->position = ++$position;
                    $copy->save();

                    foreach ($question->images as $image) {
                        $copy->images()->create([
                            'path' => QuestionMedia::copyFile($image->path, $image->mime, $written),
                            'mime' => $image->mime,
                            'size_bytes' => $image->size_bytes,
                            'sha256' => $image->sha256,
                            'position' => $image->position,
                        ]);
                    }

                    foreach ($question->options as $option) {
                        $copy->options()->create([
                            'label' => $option->label,
                            'is_correct' => $option->is_correct,
                            'position' => $option->position,
                            'image_path' => $option->image_path === null
                                ? null
                                : QuestionMedia::copyFile($option->image_path, $option->image_mime, $written),
                            'image_mime' => $option->image_mime,
                            'image_size_bytes' => $option->image_size_bytes,
                            'image_sha256' => $option->image_sha256,
                        ]);
                    }

                    AuditLog::record('questions.question_copied', $actor, $destination);
                }

                return $destination;
            });
        } catch (Throwable $exception) {
            QuestionMedia::remove($written);

            throw $exception;
        }
    }

    public function move(User $actor, TriviaEvent $event, string $questionId, array $input): int
    {
        $data = Validator::make($input, [
            'direction' => ['nullable', 'required_without:position', 'prohibits:position', Rule::in(['up', 'down'])],
            'position' => ['nullable', 'required_without:direction', 'prohibits:direction', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($actor, $event, $questionId, $data): int {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless($event->state === EventState::Draft, 422);

            $questions = $event->questions()->orderBy('position')->get(['id', 'position']);
            $index = $questions->search(fn (TriviaQuestion $question): bool => $question->id === $questionId);
            abort_if($index === false, 404);

            $target = match ($data['direction'] ?? null) {
                'up' => max(0, $index - 1),
                'down' => min($questions->count() - 1, $index + 1),
                default => (int) $data['position'] - 1,
            };
            if ($target >= $questions->count()) {
                throw ValidationException::withMessages(['position' => 'Enter a question position between 1 and '.$questions->count().'.']);
            }
            if ($target === $index) {
                return $index + 1;
            }

            // Use a temporary vacant position, then rotate the occupied positions.
            // This preserves the unique index even on MariaDB and with gaps from deletions.
            $moving = $questions[$index];
            $vacant = $moving->position;
            $moving->position = ((int) $questions->max('position')) + 1;
            $moving->save();
            $step = $target > $index ? 1 : -1;
            for ($i = $index; $i !== $target; $i += $step) {
                $neighbor = $questions[$i + $step];
                $previous = $neighbor->position;
                $neighbor->position = $vacant;
                $neighbor->save();
                $vacant = $previous;
            }
            $moving->position = $vacant;
            $moving->save();

            AuditLog::record('questions.question_reordered', $actor, $event);

            return $target + 1;
        });
    }
}
