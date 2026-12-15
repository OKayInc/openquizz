<?php

namespace App\Domain\Questions;

use App\Domain\Questions\Providers\FileQuestionSchema;
use App\Models\CatalogueVersion;

/** Exact text/answer identity; media and editorial metadata need separate review. */
final class CatalogueTextIdentity
{
    public static function question(array $input): string
    {
        $identity = ['prompt' => trim($input['prompt']), 'answer_type' => $input['answer_type']];
        if ($input['answer_type'] === 'multiple_choice') {
            $identity['options'] = array_map(fn ($label): string => trim($label ?? ''), $input['options']);
            $identity['correct_option'] = (int) $input['correct_option'];
        } else {
            $identity['exact_answer'] = trim($input['exact_answer'] ?? '');
            if ($input['answer_type'] === 'text' && ($input['alternative_answers'] ?? []) !== []) {
                $alternatives = array_values(array_unique(array_map('trim', $input['alternative_answers'] ?? [])));
                sort($alternatives, SORT_STRING);
                if ($alternatives !== []) {
                    $identity['alternative_answers'] = $alternatives;
                }
            }
        }

        return FileQuestionSchema::fingerprint($identity);
    }

    public static function version(CatalogueVersion $version): string
    {
        return self::snapshot($version->prompt, $version->answer_type, $version->snapshot);
    }

    public static function snapshot(string $prompt, string $type, array $snapshot): string
    {
        $input = ['prompt' => $prompt, 'answer_type' => $type];
        if ($type === 'multiple_choice') {
            $options = $snapshot['options'] ?? [];
            $input['options'] = array_map(fn (array $option): string => (string) ($option['label'] ?? ''), $options);
            $input['correct_option'] = array_search(true, array_column($options, 'is_correct'), true);
        } else {
            $input['exact_answer'] = $snapshot['exact_answer'] ?? null;
            if (($snapshot['alternative_answers'] ?? []) !== [] && ($snapshot['alternative_answers'] ?? null) !== null) {
                $input['alternative_answers'] = $snapshot['alternative_answers'];
            }
        }

        return self::question($input);
    }
}
