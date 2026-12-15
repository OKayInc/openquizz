<?php

namespace App\Domain\Questions;

use App\Models\CatalogueMedia;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Each direction creates independent files. Only the importing event owns its editable copies. */
final class CatalogueSnapshot
{
    private const QUESTION_FIELDS = ['exact_answer', 'alternative_answers', 'answer_mode', 'buzzer_delivery', 'time_limit_seconds', 'is_tiebreaker'];

    public static function fingerprint(TriviaQuestion $question): string
    {
        // Includes the option keys and image order, even when updated_at did not change.
        $source = [
            $question->getAttributes(), $question->category?->getAttributes(),
            $question->images->map->getAttributes(), $question->options->map->getAttributes(),
        ];

        return hash_hmac('sha256', serialize($source), config('app.key'));
    }

    public static function capture(TriviaQuestion $question, CatalogueVersion $version, array &$written): void
    {
        $version->prompt = $question->prompt;
        $version->answer_type = $question->answer_type->value;
        $version->snapshot = [
            ...$question->only(self::QUESTION_FIELDS),
            'options' => $question->options->map->only(['label', 'is_correct', 'position'])->all(),
        ];
        $version->text_fingerprint = CatalogueTextIdentity::version($version);
        $version->save();

        foreach ($question->images as $image) {
            $version->media()->create([
                'kind' => 'prompt',
                ...$image->only(['position', 'mime', 'size_bytes', 'sha256']),
                'path' => QuestionMedia::copyFile($image->path, $image->mime, $written),
            ]);
        }
        foreach ($question->options as $option) {
            if ($option->image_path !== null) {
                $version->media()->create([
                    'kind' => 'option',
                    'position' => $option->position,
                    'path' => QuestionMedia::copyFile($option->image_path, $option->image_mime, $written),
                    'mime' => $option->image_mime,
                    'size_bytes' => $option->image_size_bytes,
                    'sha256' => $option->image_sha256,
                ]);
            }
        }
    }

    public static function append(CatalogueVersion $version, TriviaEvent $event, array &$written): TriviaQuestion
    {
        $category = $version->category === null ? null : $event->questionCategories()->firstOrCreate(
            ['name_key' => hash('sha256', mb_strtolower($version->category, 'UTF-8'))],
            ['name' => $version->category],
        );
        $question = $event->questions()->make([
            'prompt' => $version->prompt,
            'answer_type' => $version->answer_type,
            'question_category_id' => $category?->id,
            ...array_intersect_key($version->snapshot, array_flip(self::QUESTION_FIELDS)),
            ...QuestionClassification::values($version),
        ]);
        $question->position = 1 + (int) $event->questions()->max('position');
        $question->catalogue_version_id = $version->id;
        $question->save();

        foreach ($version->media->where('kind', 'prompt') as $image) {
            $question->images()->create(['position' => $image->position, ...self::copyImage($image, $written)]);
        }
        $images = $version->media->where('kind', 'option')->keyBy('position');
        foreach ($version->snapshot['options'] as $option) {
            $image = $images->get($option['position']);
            $question->options()->create([
                ...$option,
                ...QuestionMedia::optionAttributes($image ? self::copyImage($image, $written) : null),
            ]);
        }

        return $question;
    }

    public static function copyImage(CatalogueMedia $image, array &$written): array
    {
        $path = QuestionMedia::copyFile($image->path, $image->mime, $written);
        if (! hash_equals($image->sha256, hash('sha256', Storage::disk(QuestionMedia::DISK)->get($path)))) {
            throw ValidationException::withMessages(['image' => 'A catalogue image has changed. Restore it before importing.']);
        }

        return ['path' => $path, ...$image->only(['mime', 'size_bytes', 'sha256'])];
    }
}
