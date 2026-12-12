<?php

namespace App\Domain\Gameplay;

use Normalizer;

final class AnswerJudge
{
    /** Validate submissions against the public question without consulting its answer key. */
    public static function valid(string $type, string $given, array $question): bool
    {
        $given = trim($given);

        return match ($type) {
            'multiple_choice' => in_array($given, array_column($question['options'] ?? [], 'id'), true),
            'text' => mb_strlen($given) <= 2000 && self::text($given) !== '',
            'number' => self::decimal($given) !== null,
            'date' => preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $given, $parts) === 1
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]),
            default => false,
        };
    }

    public static function matches(string $type, string $given, array $key): bool
    {
        $given = trim($given);
        if ($type === 'multiple_choice') {
            return in_array($given, $key['correct_option_ids'] ?? [], true);
        }
        if (! self::valid($type, $given, []) || ! isset($key['exact_answer'])) {
            return false;
        }

        $expected = trim($key['exact_answer']);
        if ($type === 'text') {
            $answer = self::text($given);
            foreach ([$expected, ...($key['alternative_answers'] ?? [])] as $candidate) {
                if (self::text($candidate) === $answer) {
                    return true;
                }
            }

            return false;
        }

        return $type === 'number'
            ? self::decimal($given) === self::decimal($expected)
            : $expected === $given;
    }

    private static function text(string $value): string
    {
        $normalized = Normalizer::normalize(mb_convert_case($value, MB_CASE_FOLD, 'UTF-8'), Normalizer::FORM_D);
        $letters = preg_replace('/[^\p{L}\p{N}\s]+/u', '', (string) $normalized);

        return trim(preg_replace('/\s+/u', ' ', $letters ?? '') ?? '');
    }

    /** Canonical signed decimal string. Never convert to a floating-point number. */
    private static function decimal(string $value): ?string
    {
        if (mb_strlen($value) > 100 || preg_match('/\A([+−-]?)([0-9]+)(?:[.,]([0-9]+))?\z/u', $value, $parts) !== 1) {
            return null;
        }

        $integer = ltrim($parts[2], '0') ?: '0';
        $fraction = rtrim($parts[3] ?? '', '0');
        $negative = in_array($parts[1], ['-', '−'], true) && ($integer !== '0' || $fraction !== '');

        return ($negative ? '-' : '').$integer.($fraction === '' ? '' : '.'.$fraction);
    }
}
