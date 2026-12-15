<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Validation\ValidationException;

/** A deliberately small interchange format: plain values, never uploads or URLs to fetch. */
final class FileQuestionSchema
{
    public const FIELDS = [
        'prompt', 'answer_type', 'options', 'option_a', 'option_b', 'option_c', 'option_d',
        'option_e', 'option_f', 'option_g', 'option_h', 'correct_option', 'exact_answer',
        'alternative_answers', 'answer_mode', 'buzzer_delivery', 'is_tiebreaker', 'time_limit_seconds',
        'category', 'subcategory', 'tags', 'difficulty', 'language', 'audience_tags',
        'education_level', 'country', 'geographic_relevance', 'source', 'supporting_references',
        'licence', 'copyright', 'access', 'recommended_correct_points', 'recommended_incorrect_penalty',
        'valid_from', 'valid_until', 'review_on',
    ];

    public const TEMPLATE_FIELDS = [
        'prompt', 'answer_type', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_option',
        'exact_answer', 'alternative_answers', 'category', 'subcategory', 'tags', 'language',
        'audience_tags', 'education_level', 'country', 'source', 'supporting_references', 'licence',
        'time_limit_seconds', 'recommended_correct_points', 'recommended_incorrect_penalty',
    ];

    public static function normalize(array $raw): array
    {
        if (array_is_list($raw) || array_diff(array_keys($raw), self::FIELDS) !== []) {
            throw ValidationException::withMessages(['row' => 'Use a question object containing only the documented import fields.']);
        }

        $data = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $raw);
        $data += ['country' => null, 'education_level' => null, 'audience_tags' => [], 'access' => 'free'];
        foreach (['country', 'education_level', 'answer_mode', 'time_limit_seconds', 'recommended_correct_points', 'recommended_incorrect_penalty', 'valid_from', 'valid_until', 'review_on'] as $field) {
            if (($data[$field] ?? null) === '') {
                $data[$field] = null;
            }
        }
        foreach (['buzzer_delivery', 'is_tiebreaker'] as $field) {
            if (array_key_exists($field, $data) && in_array($data[$field], [null, ''], true)) {
                unset($data[$field]);
            }
        }
        foreach (['audience_tags', 'alternative_answers'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = array_values(array_filter(array_map('trim', explode('|', $data[$field])), fn (string $value): bool => $value !== ''));
            }
        }

        $letters = range('a', 'h');
        $flatOptions = array_intersect_key($data, array_flip(array_map(fn (string $letter): string => 'option_'.$letter, $letters)));
        if (isset($data['options']) && array_filter($flatOptions, fn (mixed $value): bool => $value !== null && $value !== '') !== []) {
            throw ValidationException::withMessages(['options' => 'Use either an options array or option_a through option_h columns.']);
        }
        if (! isset($data['options']) && $flatOptions !== []) {
            $data['options'] = array_map(fn (string $letter): mixed => $data['option_'.$letter] ?? null, $letters);
            while ($data['options'] !== [] && in_array(end($data['options']), [null, ''], true)) {
                array_pop($data['options']);
            }
        }
        foreach ($letters as $letter) {
            unset($data['option_'.$letter]);
        }
        if (is_array($data['options'] ?? null)) {
            $data['options'] = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $data['options']);
        }
        if (is_string($data['correct_option'] ?? null)) {
            if (preg_match('/\A[A-Ha-h]\z/', $data['correct_option'])) {
                $data['correct_option'] = ord(strtolower($data['correct_option'])) - ord('a');
            } elseif (preg_match('/\A[0-7]\z/', $data['correct_option'])) {
                $data['correct_option'] = (int) $data['correct_option'];
            }
        }

        return $data;
    }

    public static function fingerprint(array $raw): string
    {
        try {
            $data = self::normalize($raw);
            $options = $data['options'] ?? [];
            $correct = $data['correct_option'] ?? null;
            if (($data['answer_type'] ?? null) === 'multiple_choice' && is_array($options)
                && is_int($correct) && array_key_exists($correct, $options)
                && count(array_filter($options, 'is_string')) === count($options)) {
                $answer = $options[$correct];
                unset($options[$correct]);
                sort($options, SORT_STRING);
                $identity = [$data['prompt'] ?? null, 'multiple_choice', $answer, array_values($options)];
            } else {
                $identity = array_intersect_key($data, array_flip([
                    'prompt', 'answer_type', 'options', 'correct_option', 'exact_answer', 'alternative_answers',
                ]));
            }
        } catch (ValidationException) {
            // Malformed source rows still need a stable identity and an audit trail.
            $identity = $raw;
        }

        return hash('sha256', json_encode(self::canonical($identity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public static function templateRow(): array
    {
        return [
            'prompt' => 'Which shape has three sides?',
            'answer_type' => 'multiple_choice',
            'option_a' => 'Circle',
            'option_b' => 'Triangle',
            'option_c' => 'Square',
            'option_d' => '',
            'correct_option' => 'B',
            'category' => 'Geometry',
            'language' => 'en',
            'audience_tags' => 'Families|Primary students',
            'source' => 'Original example question',
            'licence' => 'CC0 1.0',
            'time_limit_seconds' => 20,
        ];
    }

    public static function headers(array $headers): array
    {
        $headers = array_map(fn (mixed $value): string => trim((string) $value), $headers);
        if (count($headers) !== count(array_unique($headers))
            || array_diff($headers, array_diff(self::FIELDS, ['options'])) !== []
            || array_diff(['prompt', 'answer_type'], $headers) !== []) {
            throw ValidationException::withMessages([
                'file' => 'The header must contain prompt and answer_type, use documented column names, and have no blank or duplicate columns.',
            ]);
        }

        return $headers;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
