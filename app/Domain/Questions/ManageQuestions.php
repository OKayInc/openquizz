<?php

namespace App\Domain\Questions;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\AnswerJudge;
use App\Domain\Gameplay\AnswerMode;
use App\Domain\Identity\AuditLog;
use App\Models\QuestionCategory;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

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
        $written = [];

        try {
            return DB::transaction(function () use ($actor, $event, $questionId, $input, &$written): TriviaQuestion {
                $event = $this->lockDraft($actor, $event);
                $question = $questionId === null
                    ? $event->questions()->make()
                    : $event->questions()->findOrFail($questionId);
                $data = $this->validate($event, $input);
                $multipleChoice = $data['answer_type'] === AnswerType::MultipleChoice->value;
                $oldOptions = $question->exists ? $question->options()->get()->keyBy('id') : collect();
                $prepared = $multipleChoice ? $this->prepareOptions($data, $oldOptions) : [];
                $uploads = $data['question_images'] ?? [];
                $imageCount = $question->exists ? $question->images()->count() : 0;
                if ($imageCount + count($uploads) > QuestionMedia::MAX_PROMPT_IMAGES) {
                    throw ValidationException::withMessages(['question_images' => 'A question can have at most eight images.']);
                }

                $question->fill([
                    'prompt' => $data['prompt'],
                    'question_category_id' => $data['question_category_id'] ?? null,
                    'answer_type' => $data['answer_type'],
                    'exact_answer' => $multipleChoice ? null : $data['exact_answer'],
                    'answer_mode' => $data['answer_mode'] ?? null,
                    'buzzer_delivery' => $data['buzzer_delivery'] ?? 'verbal',
                    'alternative_answers' => $data['alternative_answers'] ?? null,
                    'is_tiebreaker' => $data['is_tiebreaker'] ?? false,
                    'time_limit_seconds' => $data['time_limit_seconds'] ?? null,
                ]);
                if ($question->catalogue_version_id && (
                    $uploads || $question->isDirty(['prompt', 'answer_type', 'exact_answer'])
                    || ($question->getOriginal('alternative_answers') ?? []) !== ($question->alternative_answers ?? [])
                    || $this->changedOptions($oldOptions, $prepared, (int) ($data['correct_option'] ?? -1))
                )) {
                    $question->catalogue_version_id = null;
                }
                if (! $question->exists) {
                    $question->position = ((int) $event->questions()->max('position')) + 1;
                }
                $question->save();

                $position = (int) $question->images()->reorder()->max('position');
                foreach ($uploads as $upload) {
                    $question->images()->create([
                        ...QuestionMedia::store($upload, $written),
                        'position' => ++$position,
                    ]);
                }

                // Draft option rows may be replaced, but retained files are explicitly
                // carried over from the scoped option IDs submitted by the editor.
                $oldPaths = $oldOptions->pluck('image_path')->filter()->all();
                $retainedPaths = [];
                $question->options()->delete();
                $position = 0;
                foreach ($prepared as $index => $item) {
                    $image = $item['upload'] instanceof UploadedFile
                        ? QuestionMedia::store($item['upload'], $written)
                        : $item['image'];
                    if ($image !== null) {
                        $retainedPaths[] = $image['path'];
                    }
                    $question->options()->create([
                        'label' => $item['label'],
                        'is_correct' => $index === (int) $data['correct_option'],
                        'position' => ++$position,
                        ...QuestionMedia::optionAttributes($image),
                    ]);
                }

                $obsolete = array_diff($oldPaths, $retainedPaths);
                DB::afterCommit(fn () => QuestionMedia::remove($obsolete));
                AuditLog::record('questions.question_saved', $actor, $event);

                return $question;
            });
        } catch (Throwable $exception) {
            QuestionMedia::remove($written);

            throw $exception;
        }
    }

    /** The editor regenerates option IDs even for a change to just the clock. */
    private function changedOptions(Collection $old, array $prepared, int $correctIndex): bool
    {
        $before = $old->values()->map(fn ($option) => [$option->label, $option->is_correct, $option->image_sha256])->all();
        $after = [];
        foreach ($prepared as $index => $item) {
            if ($item['upload']) {
                return true;
            }
            $after[] = [$item['label'], $index === $correctIndex, $item['image']['sha256'] ?? null];
        }

        return $before !== $after;
    }

    private function validate(TriviaEvent $event, array $input): array
    {
        if (is_string($input['alternative_answers'] ?? null)) {
            $input['alternative_answers'] = array_values(array_filter(
                array_map('trim', preg_split('/\R/u', $input['alternative_answers']) ?: []),
                fn (string $line): bool => $line !== '',
            ));
        }

        $data = Validator::make($input, [
            'prompt' => ['required', 'string', 'max:10000'],
            'question_category_id' => [
                'nullable', 'uuid',
                Rule::exists('question_categories', 'id')->where('trivia_event_id', $event->id),
            ],
            'answer_type' => ['required', Rule::enum(AnswerType::class)],
            'exact_answer' => [
                'exclude_if:answer_type,multiple_choice', 'required', 'string', 'max:2000',
            ],
            'options' => ['exclude_unless:answer_type,multiple_choice', 'required', 'array', 'list', 'min:2', 'max:8'],
            'options.*' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'string', 'max:1000'],
            'correct_option' => ['exclude_unless:answer_type,multiple_choice', 'required', 'integer', 'min:0', 'max:7'],
            'option_ids' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'array:0,1,2,3,4,5,6,7'],
            'option_ids.*' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'uuid', 'distinct'],
            'option_images' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'array:0,1,2,3,4,5,6,7'],
            'option_images.*' => ['exclude_unless:answer_type,multiple_choice', ...QuestionMedia::rules()],
            'remove_option_images' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'array:0,1,2,3,4,5,6,7'],
            'remove_option_images.*' => ['exclude_unless:answer_type,multiple_choice', 'boolean'],
            'question_images' => ['nullable', 'array', 'list', 'max:8'],
            'question_images.*' => QuestionMedia::rules(),
            'correct_points' => ['prohibited'],
            'incorrect_penalty' => ['prohibited'],
            'answer_mode' => ['nullable', Rule::enum(AnswerMode::class)],
            'buzzer_delivery' => ['sometimes', 'required', Rule::in(['phone', 'verbal'])],
            'alternative_answers' => ['exclude_unless:answer_type,text', 'nullable', 'array', 'list', 'max:100'],
            'alternative_answers.*' => ['exclude_unless:answer_type,text', 'required', 'string', 'max:2000'],
            'is_tiebreaker' => ['sometimes', 'boolean'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
        ])->validate();

        if (trim($data['prompt']) === '') {
            throw ValidationException::withMessages(['prompt' => 'Enter the question text.']);
        }
        if ($data['answer_type'] !== AnswerType::MultipleChoice->value
            && ! AnswerJudge::valid($data['answer_type'], $data['exact_answer'], [])) {
            throw ValidationException::withMessages(['exact_answer' => 'Enter a valid answer for this format.']);
        }
        foreach ($data['alternative_answers'] ?? [] as $alternative) {
            if (! AnswerJudge::valid('text', $alternative, [])) {
                throw ValidationException::withMessages(['alternative_answers' => 'Each alternative needs a letter or digit.']);
            }
        }

        return $data;
    }

    private function prepareOptions(array $data, Collection $oldOptions): array
    {
        $prepared = [];
        $seen = [];
        $ids = $data['option_ids'] ?? [];
        $uploads = $data['option_images'] ?? [];
        $removals = $data['remove_option_images'] ?? [];
        foreach ([$ids, $uploads, $removals] as $fields) {
            if (array_diff_key($fields, $data['options']) !== []) {
                throw ValidationException::withMessages(['options' => 'Image fields must refer to an answer option.']);
            }
        }
        if ($oldOptions->contains(fn ($option) => $option->image_path !== null) && ! array_key_exists('option_ids', $data)) {
            throw ValidationException::withMessages(['options' => 'Reload the editor to preserve existing option images.']);
        }
        foreach ($data['options'] as $index => $label) {
            $label = trim($label ?? '');
            $id = $ids[$index] ?? null;
            $existing = $id === null ? null : $oldOptions->get($id);
            if ($id !== null && $existing === null) {
                throw ValidationException::withMessages(['options' => 'An answer option is no longer valid. Reload the question editor.']);
            }

            $upload = $uploads[$index] ?? null;
            $remove = (bool) ($removals[$index] ?? false);
            $image = null;
            if ($existing?->image_path !== null && ! $remove && $upload === null) {
                $image = [
                    'path' => $existing->image_path,
                    'mime' => $existing->image_mime,
                    'size_bytes' => $existing->image_size_bytes,
                    'sha256' => $existing->image_sha256,
                ];
            }
            if ($label === '' && $image === null && $upload === null) {
                continue;
            }

            $digest = $upload instanceof UploadedFile ? QuestionMedia::digest($upload) : ($image['sha256'] ?? null);
            $key = serialize([$label, $digest]);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['options' => 'Answer options must be distinct in text or image.']);
            }
            $seen[$key] = true;
            $prepared[$index] = ['label' => $label === '' ? null : $label, 'image' => $image, 'upload' => $upload];
        }

        if (count($prepared) < 2) {
            throw ValidationException::withMessages(['options' => 'Enter at least two text or image answer options.']);
        }
        if (! array_key_exists((int) $data['correct_option'], $prepared)) {
            throw ValidationException::withMessages(['correct_option' => 'Select a nonempty answer option as correct.']);
        }

        return $prepared;
    }

    public function moveImage(User $actor, TriviaEvent $event, string $questionId, string $imageId, string $direction): void
    {
        DB::transaction(function () use ($actor, $event, $questionId, $imageId, $direction): void {
            $event = $this->lockDraft($actor, $event);
            $question = $event->questions()->findOrFail($questionId);
            $image = $question->images()->findOrFail($imageId);
            $direction = Validator::make(['direction' => $direction], ['direction' => ['required', Rule::in(['up', 'down'])]])->validate()['direction'];
            $up = $direction === 'up';
            $neighbor = $question->images()->reorder()
                ->where('position', $up ? '<' : '>', $image->position)
                ->orderBy('position', $up ? 'desc' : 'asc')->first();
            if ($neighbor === null) {
                return;
            }
            $position = $image->position;
            $next = $neighbor->position;
            $image->update(['position' => ((int) $question->images()->reorder()->max('position')) + 1]);
            $neighbor->update(['position' => $position]);
            $image->update(['position' => $next]);
            if ($question->catalogue_version_id) {
                $question->catalogue_version_id = null;
                $question->save();
            }
            AuditLog::record('questions.image_moved', $actor, $event);
        });
    }

    public function deleteImage(User $actor, TriviaEvent $event, string $questionId, string $imageId): void
    {
        DB::transaction(function () use ($actor, $event, $questionId, $imageId): void {
            $event = $this->lockDraft($actor, $event);
            $question = $event->questions()->findOrFail($questionId);
            $image = $question->images()->findOrFail($imageId);
            if ($question->catalogue_version_id) {
                $question->catalogue_version_id = null;
                $question->save();
            }
            $path = $image->path;
            $image->delete();
            DB::afterCommit(fn () => QuestionMedia::remove([$path]));
            AuditLog::record('questions.image_deleted', $actor, $event);
        });
    }

    public function delete(User $actor, TriviaEvent $event, string $questionId): void
    {
        DB::transaction(function () use ($actor, $event, $questionId): void {
            $event = $this->lockDraft($actor, $event);
            $question = $event->questions()->findOrFail($questionId);
            $paths = [
                ...$question->images()->pluck('path')->all(),
                ...$question->options()->pluck('image_path')->filter()->all(),
            ];
            $question->delete();
            DB::afterCommit(fn () => QuestionMedia::remove($paths));
            AuditLog::record('questions.question_deleted', $actor, $event);
        });
    }
}
