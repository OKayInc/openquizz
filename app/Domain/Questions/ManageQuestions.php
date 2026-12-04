<?php

namespace App\Domain\Questions;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Models\QuestionCategory;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ManageQuestions
{
    private function lockDraft(User $actor, TriviaEvent $event): TriviaEvent
    {
        $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
        Gate::forUser($actor->fresh())->authorize('manage', $event);
        abort_unless($event->state === EventState::Draft, 422);

        return $event;
    }

    public function saveCategory(User $actor, TriviaEvent $event, ?string $categoryId, array $input): QuestionCategory
    {
        return DB::transaction(function () use ($actor, $event, $categoryId, $input): QuestionCategory {
            $event = $this->lockDraft($actor, $event);
            $category = $categoryId === null
                ? $event->questionCategories()->make()
                : $event->questionCategories()->findOrFail($categoryId);
            $name = Validator::make($input, ['name' => ['required', 'string', 'max:120']])->validate()['name'];
            $name = trim($name);
            if ($name === '') {
                throw ValidationException::withMessages(['name' => 'Enter a category name.']);
            }

            $key = hash('sha256', mb_strtolower($name, 'UTF-8'));
            $duplicate = $event->questionCategories()->where('name_key', $key);
            if ($category->exists) {
                $duplicate->whereKeyNot($category->id);
            }
            if ($duplicate->exists()) {
                throw ValidationException::withMessages(['name' => 'This event already has a category with that name.']);
            }

            $category->fill(['name' => $name, 'name_key' => $key])->save();
            AuditLog::record('questions.category_saved', $actor, $event);

            return $category;
        });
    }

    public function deleteCategory(User $actor, TriviaEvent $event, string $categoryId): void
    {
        DB::transaction(function () use ($actor, $event, $categoryId): void {
            $event = $this->lockDraft($actor, $event);
            // Deleting a category uncategorizes its questions; it never deletes them.
            $event->questionCategories()->findOrFail($categoryId)->delete();
            AuditLog::record('questions.category_deleted', $actor, $event);
        });
    }

    public function save(User $actor, TriviaEvent $event, ?string $questionId, array $input): TriviaQuestion
    {
        return DB::transaction(function () use ($actor, $event, $questionId, $input): TriviaQuestion {
            $event = $this->lockDraft($actor, $event);
            $question = $questionId === null
                ? $event->questions()->make()
                : $event->questions()->findOrFail($questionId);
            $data = $this->validate($event, $input);
            $multipleChoice = $data['answer_type'] === AnswerType::MultipleChoice->value;

            $question->fill([
                'prompt' => $data['prompt'],
                'question_category_id' => $data['question_category_id'] ?? null,
                'answer_type' => $data['answer_type'],
                'exact_answer' => $multipleChoice ? null : $data['exact_answer'],
                'correct_points' => $data['correct_points'] ?? null,
                'incorrect_penalty' => $data['incorrect_penalty'] ?? null,
                'time_limit_seconds' => $data['time_limit_seconds'] ?? null,
            ]);
            if (! $question->exists) {
                $question->position = ((int) $event->questions()->max('position')) + 1;
            }
            $question->save();

            // Options are draft configuration, not historical answer records.
            $question->options()->delete();
            if ($multipleChoice) {
                $position = 0;
                foreach ($data['options'] as $index => $label) {
                    if ($label === null || trim($label) === '') {
                        continue;
                    }
                    $question->options()->create([
                        'label' => $label,
                        'is_correct' => $index === (int) $data['correct_option'],
                        'position' => ++$position,
                    ]);
                }
            }

            AuditLog::record('questions.question_saved', $actor, $event);

            return $question;
        });
    }

    private function validate(TriviaEvent $event, array $input): array
    {
        $data = Validator::make($input, [
            'prompt' => ['required', 'string', 'max:10000'],
            'question_category_id' => [
                'nullable', 'uuid',
                Rule::exists('question_categories', 'id')->where('trivia_event_id', $event->id),
            ],
            'answer_type' => ['required', Rule::enum(AnswerType::class)],
            'exact_answer' => [
                'exclude_if:answer_type,multiple_choice', 'required', 'string', 'max:2000',
                Rule::when(($input['answer_type'] ?? null) === 'number', ['max:100', 'regex:/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/']),
                Rule::when(($input['answer_type'] ?? null) === 'date', ['date_format:Y-m-d']),
            ],
            'options' => ['exclude_unless:answer_type,multiple_choice', 'required', 'array', 'list', 'min:2', 'max:8'],
            'options.*' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'string', 'max:1000'],
            'correct_option' => ['exclude_unless:answer_type,multiple_choice', 'required', 'integer', 'min:0', 'max:7'],
            'correct_points' => ['nullable', 'required_with:incorrect_penalty', 'integer', 'min:1', 'max:999999'],
            'incorrect_penalty' => ['nullable', 'required_with:correct_points', 'integer', 'min:2', 'max:1000000', 'gt:correct_points'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
        ])->validate();

        if (trim($data['prompt']) === '') {
            throw ValidationException::withMessages(['prompt' => 'Enter the question text.']);
        }

        if ($data['answer_type'] === AnswerType::MultipleChoice->value) {
            $labels = array_filter($data['options'], fn (?string $label): bool => $label !== null && trim($label) !== '');
            if (count($labels) < 2) {
                throw ValidationException::withMessages(['options' => 'Enter at least two answer options.']);
            }
            if (count(array_unique(array_map('trim', $labels))) !== count($labels)) {
                throw ValidationException::withMessages(['options' => 'Text answer options must be distinct.']);
            }
            if (! array_key_exists((int) $data['correct_option'], $labels)) {
                throw ValidationException::withMessages(['correct_option' => 'Select a nonempty answer option as correct.']);
            }
        } elseif (trim($data['exact_answer']) === '') {
            throw ValidationException::withMessages(['exact_answer' => 'Enter the exact answer.']);
        }

        return $data;
    }

    public function delete(User $actor, TriviaEvent $event, string $questionId): void
    {
        DB::transaction(function () use ($actor, $event, $questionId): void {
            $event = $this->lockDraft($actor, $event);
            $event->questions()->findOrFail($questionId)->delete();
            AuditLog::record('questions.question_deleted', $actor, $event);
        });
    }
}
