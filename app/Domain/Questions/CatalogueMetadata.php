<?php

namespace App\Domain\Questions;

use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Descriptive metadata and recommendations belong to a specific revision. */
final class CatalogueMetadata
{
    public const FIELDS = [
        'category', 'subcategory', 'tags', 'difficulty', 'language', 'translation_of_id',
        'audience', 'education_level', 'country', 'geographic_relevance',
        'source', 'supporting_references', 'licence', 'copyright', 'access',
        'recommended_correct_points', 'recommended_incorrect_penalty',
        'valid_from', 'valid_until', 'review_on',
    ];

    public static function validate(User $actor, array $input, ?CatalogueVersion $previous = null): array
    {
        $values = array_intersect_key($input, array_flip(self::FIELDS));
        foreach ($values as &$value) {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
        }
        unset($value);
        $values['access'] ??= 'free';

        $rules = [
            'category' => ['nullable', 'string', 'max:120'],
            'subcategory' => ['nullable', 'string', 'max:120'],
            'tags' => ['nullable', 'string', 'max:255'],
            'difficulty' => ['nullable', 'in:easy,medium,hard'],
            'language' => ['nullable', 'string', 'max:35', 'regex:/\A[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*\z/'],
            'translation_of_id' => ['nullable', 'uuid'],
            'audience' => ['nullable', 'string', 'max:255'],
            'education_level' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'size:2', 'regex:/\A[a-zA-Z]{2}\z/'],
            'geographic_relevance' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:500'],
            'supporting_references' => ['nullable', 'string', 'max:10000'],
            'licence' => ['nullable', 'string', 'max:255'],
            'copyright' => ['nullable', 'string', 'max:500'],
            'access' => ['required', 'in:free,paid'],
            'recommended_correct_points' => ['nullable', 'required_with:recommended_incorrect_penalty', 'integer', 'min:1', 'max:1000000'],
            'recommended_incorrect_penalty' => ['nullable', 'required_with:recommended_correct_points', 'integer', 'min:1', 'max:1000000'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'review_on' => ['nullable', 'date_format:Y-m-d'],
        ];
        $data = Validator::make($values, $rules, [
            'language.regex' => 'Use a language code such as en, fr, es or en-CA.',
            'country.regex' => 'Use a two-letter country code such as CA.',
            'recommended_correct_points.required_with' => 'Supply both the suggested reward and penalty.',
            'recommended_incorrect_penalty.required_with' => 'Supply both the suggested reward and penalty.',
        ])->validate();
        $data = array_replace(array_fill_keys(self::FIELDS, null), $data);

        if ($data['recommended_correct_points'] !== null
            && $data['recommended_incorrect_penalty'] <= $data['recommended_correct_points']) {
            throw ValidationException::withMessages([
                'recommended_incorrect_penalty' => 'The suggested penalty must be larger than the reward. Enter a positive penalty amount.',
            ]);
        }
        if ($data['valid_from'] !== null && $data['valid_until'] !== null && $data['valid_until'] < $data['valid_from']) {
            throw ValidationException::withMessages(['valid_until' => 'The end date must be on or after the start date.']);
        }
        if ($data['translation_of_id'] !== null) {
            $related = CatalogueItem::query()->where('owner_id', $actor->id)->find($data['translation_of_id']);
            if ($related === null || $related->id === $previous?->catalogue_item_id) {
                throw ValidationException::withMessages(['translation_of_id' => 'Choose another question from your own catalogue as the related translation.']);
            }
        }
        if ($data['country'] !== null) {
            $data['country'] = strtoupper($data['country']);
        }
        if ($data['language'] !== null) {
            $parts = explode('-', $data['language']);
            $parts[0] = strtolower($parts[0]);
            foreach ($parts as $index => &$part) {
                if ($index > 0) {
                    $part = match (true) {
                        strlen($part) === 2 && ctype_alpha($part) => strtoupper($part),
                        strlen($part) === 4 && ctype_alpha($part) => ucfirst(strtolower($part)),
                        default => strtolower($part),
                    };
                }
            }
            unset($part);
            $data['language'] = implode('-', $parts);
        }

        return $data;
    }
}
