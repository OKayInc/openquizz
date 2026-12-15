<?php

namespace App\Domain\Questions;

use App\Domain\Gameplay\AnswerJudge;
use App\Domain\Gameplay\AnswerMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The same content rules apply to event questions and catalogue authoring. */
final class QuestionContent
{
    public static function validate(array $input, array $extraRules = []): array
    {
        if (is_string($input['alternative_answers'] ?? null)) {
            $input['alternative_answers'] = array_values(array_filter(
                array_map('trim', preg_split('/\R/u', $input['alternative_answers']) ?: []),
                fn (string $line): bool => $line !== '',
            ));
        }

        $data = Validator::make($input, [
            'prompt' => ['required', 'string', 'max:10000'],
            'answer_type' => ['required', Rule::enum(AnswerType::class)],
            'exact_answer' => ['exclude_if:answer_type,multiple_choice', 'required', 'string', 'max:2000'],
            'options' => ['exclude_unless:answer_type,multiple_choice', 'required', 'array', 'list', 'min:2', 'max:8'],
            'options.*' => ['exclude_unless:answer_type,multiple_choice', 'nullable', 'string', 'max:1000'],
            'correct_option' => ['exclude_unless:answer_type,multiple_choice', 'required', 'integer', 'min:0', 'max:7'],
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
            ...$extraRules,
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

    /** Prepared options carry a label, an optional stored image and an optional upload. */
    public static function validateOptions(array $prepared, int $correctIndex): void
    {
        $seen = [];
        foreach ($prepared as $item) {
            $digest = $item['upload'] instanceof UploadedFile
                ? QuestionMedia::digest($item['upload']) : ($item['image']['sha256'] ?? null);
            $key = serialize([trim($item['label'] ?? ''), $digest]);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['options' => 'Answer options must be distinct in text or image.']);
            }
            $seen[$key] = true;
        }

        if (count($prepared) < 2) {
            throw ValidationException::withMessages(['options' => 'Enter at least two text or image answer options.']);
        }
        if (! array_key_exists($correctIndex, $prepared)) {
            throw ValidationException::withMessages(['correct_option' => 'Select a nonempty answer option as correct.']);
        }
    }
}
