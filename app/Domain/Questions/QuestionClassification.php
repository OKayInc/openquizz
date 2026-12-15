<?php

namespace App\Domain\Questions;

use App\Models\CatalogueVersion;
use App\Models\TriviaQuestion;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Author-facing classification is copied with a question, independently of its answer key. */
final class QuestionClassification
{
    public const FIELDS = ['audience_tags', 'education_level', 'country'];

    public const MAX_AUDIENCE_TAGS = 20;

    public const MAX_AUDIENCE_TAG_LENGTH = 60;

    public static function values(CatalogueVersion|TriviaQuestion|null $source): array
    {
        // Old event copies predate these columns. Their selected catalogue version
        // supplies the original classification until the host saves local values.
        if ($source instanceof TriviaQuestion && ! self::hasStoredValues($source) && $source->catalogue_version_id) {
            $original = CatalogueVersion::query()->find($source->catalogue_version_id);
            if ($original !== null) {
                return self::values($original);
            }
        }

        return [
            'audience_tags' => self::audienceTags($source),
            'education_level' => $source?->education_level,
            'country' => $source === null ? 'CA' : $source->country,
        ];
    }

    public static function hasStoredValues(TriviaQuestion $question): bool
    {
        return $question->audience_tags !== null || $question->education_level !== null || $question->country !== null;
    }

    public static function audienceTags(CatalogueVersion|TriviaQuestion|null $source): array
    {
        if ($source instanceof TriviaQuestion && ! self::hasStoredValues($source) && $source->catalogue_version_id) {
            return self::audienceTags(CatalogueVersion::query()->find($source->catalogue_version_id));
        }
        if ($source?->audience_tags !== null) {
            return self::normalizeTags($source->audience_tags);
        }

        return self::legacyTags($source instanceof CatalogueVersion ? $source->audience : null);
    }

    public static function validate(array $input, CatalogueVersion|TriviaQuestion|null $previous = null): array
    {
        $current = self::values($previous);
        $values = $current;
        foreach (['education_level', 'country'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $values[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
            }
        }
        if (is_string($values['country'])) {
            $values['country'] = strtoupper($values['country']);
        }

        $levels = array_keys(QuestionClassificationOptions::educationLevels());
        $countries = array_keys(QuestionClassificationOptions::countries());
        if ($current['education_level'] !== null) {
            $levels[] = $current['education_level'];
        }
        if ($current['country'] !== null) {
            $countries[] = $current['country'];
        }
        $validated = Validator::make($values, [
            'education_level' => ['nullable', 'string', 'max:120', Rule::in($levels)],
            'country' => ['nullable', 'string', 'size:2', Rule::in($countries)],
        ], [
            'education_level.in' => 'Choose a maximum education level from the list.',
            'country.in' => 'Choose a country from the list.',
        ])->validate();

        if (array_key_exists('audience_tags', $input)) {
            $raw = ['audience_tags' => $input['audience_tags'] ?? []];
            Validator::make($raw, [
                'audience_tags' => ['array', 'list'],
                'audience_tags.*' => ['nullable', 'string'],
            ])->validate();
            $tags = self::normalizeTags($raw['audience_tags']);
        } elseif (array_key_exists('audience', $input)) {
            // Older callers can still send the former field, but all new values
            // are stored as a tag list rather than a second free-text audience.
            Validator::make($input, ['audience' => ['nullable', 'string', 'max:255']])->validate();
            $tags = self::legacyTags($input['audience']);
        } else {
            $tags = $current['audience_tags'];
        }

        $unchanged = $previous !== null && $tags === $current['audience_tags'];
        Validator::make(['audience_tags' => $tags], [
            'audience_tags' => ['array', ...($unchanged ? [] : ['max:'.self::MAX_AUDIENCE_TAGS])],
            'audience_tags.*' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($current): void {
                if (mb_strlen($value, 'UTF-8') > self::MAX_AUDIENCE_TAG_LENGTH && ! in_array($value, $current['audience_tags'], true)) {
                    $fail('Each intended audience tag must be at most '.self::MAX_AUDIENCE_TAG_LENGTH.' characters.');
                }
            }],
        ], ['audience_tags.max' => 'Choose at most '.self::MAX_AUDIENCE_TAGS.' intended audience tags.'])->validate();

        return ['audience_tags' => $tags, ...$validated];
    }

    private static function legacyTags(?string $audience): array
    {
        return self::normalizeTags(preg_split('/[,;\r\n]+/u', $audience ?? '') ?: []);
    }

    private static function normalizeTags(array $values): array
    {
        $tags = [];
        $seen = [];
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            $tag = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
            $key = mb_strtolower($tag, 'UTF-8');
            if ($tag !== '' && ! isset($seen[$key])) {
                $tags[] = $tag;
                $seen[$key] = true;
            }
        }

        return $tags;
    }
}
