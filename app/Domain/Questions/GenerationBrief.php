<?php

namespace App\Domain\Questions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class GenerationBrief
{
    public const FIELDS = ['topic', 'amount', 'answer_types', 'category', 'subcategory', 'language', 'difficulty',
        'education_level', 'country', 'audience_tags', 'geographic_relevance', 'reference_text', 'graphics', 'max_output_tokens'];

    public static function validate(array $input, int $maxAmount = 10, int $maxTokens = 16000): array
    {
        $unknown = array_diff(array_keys($input), self::FIELDS);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['brief' => 'Use only the documented generation brief fields.']);
        }
        $input += ['amount' => min(5, $maxAmount), 'answer_types' => ['multiple_choice'], 'graphics' => 'none',
            'max_output_tokens' => min(8000, $maxTokens), 'country' => null, 'audience_tags' => []];
        $data = Validator::make($input, [
            'topic' => ['required', 'string', 'max:1000'],
            'amount' => ['required', 'integer', 'min:1', 'max:'.$maxAmount],
            'answer_types' => ['required', 'array', 'list', 'min:1', 'max:4'],
            'answer_types.*' => ['required', 'distinct', Rule::enum(AnswerType::class)],
            'category' => ['nullable', 'string', 'max:120'], 'subcategory' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:35', 'regex:/\A[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*\z/'],
            'difficulty' => ['nullable', 'in:easy,medium,hard'], 'geographic_relevance' => ['nullable', 'string', 'max:255'],
            'reference_text' => ['nullable', 'string', 'max:12000'],
            'graphics' => ['required', 'in:none,suggest'],
            'max_output_tokens' => ['required', 'integer', 'min:512', 'max:'.$maxTokens],
        ])->validate();
        if (trim($data['topic']) === '') {
            throw ValidationException::withMessages(['topic' => 'Enter a topic for the questions.']);
        }
        $data = array_replace(array_fill_keys(self::FIELDS, null), $data, QuestionClassification::validate($input));
        foreach ($data as &$value) {
            if (is_string($value)) {
                $value = trim($value) === '' ? null : trim($value);
            }
        }
        unset($value);
        $data['amount'] = (int) $data['amount'];
        $data['max_output_tokens'] = (int) $data['max_output_tokens'];
        sort($data['answer_types'], SORT_STRING);

        return $data;
    }
}
