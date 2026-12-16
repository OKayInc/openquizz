<?php

namespace App\Domain\Questions;

use App\Models\CatalogueImportBatch;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueItem;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueVersion;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Frozen source content and local validation are independent of AI transport. */
final class CatalogueReviewContent
{
    public const FIELDS = [
        'prompt', 'answer_type', 'exact_answer', 'options', 'correct_option', 'alternative_answers',
        'answer_mode', 'buzzer_delivery', 'time_limit_seconds', 'is_tiebreaker',
        'prompt_image_ids', 'option_media_ids', 'question_images', 'option_images', 'remove_option_images',
        ...CatalogueMetadata::FIELDS,
    ];

    /** @return array{0: CatalogueVersion|CatalogueImportItem, 1: string, 2: array} */
    public static function target(User $actor, string $type, string $id, bool $lock = false, bool $editable = false): array
    {
        if ($type === 'catalogue_version') {
            $version = CatalogueVersion::query()->whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))->findOrFail($id);
            if ($lock) {
                CatalogueItem::query()->where('owner_id', $actor->id)->lockForUpdate()->findOrFail($version->catalogue_item_id);
                $version = CatalogueVersion::query()->with('media')->lockForUpdate()->findOrFail($id);
            } else {
                $version->load('media');
            }
            abort_if($version->status === 'retired', 409, 'A retired version cannot be reviewed.');
            if ($editable) {
                ManageCatalogue::authorizeEdit($actor, $version);
            }

            return [$version, ManageCatalogue::fingerprint($version), self::versionInput($version)];
        }

        $item = CatalogueImportItem::query()->where('user_id', $actor->id)->findOrFail($id);
        $batchQuery = CatalogueImportBatch::query()->where('user_id', $actor->id);
        if ($lock) {
            $batchQuery->lockForUpdate();
        }
        $batch = $batchQuery->findOrFail($item->batch_id);
        if ($lock) {
            $item = CatalogueImportItem::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($id);
        }
        abort_unless(in_array($item->status, ['pending_ai', 'pending_review', 'invalid'], true) && $item->duplicate_of_id === null, 409,
            'Review an active staged item, or request a review of its promoted catalogue version.');
        if ($editable) {
            abort_unless($batch->status === 'complete', 409, 'Finish retrieving this import batch before reviewing its questions.');
        }
        $fingerprint = hash('sha256', serialize([$item->raw_payload, $item->candidate, $item->provenance]));
        $input = array_intersect_key($item->candidate ?? [], array_flip(self::FIELDS));
        unset($input['question_images'], $input['option_images'], $input['remove_option_images']);
        $input['prompt_image_ids'] = [];
        $input['option_media_ids'] = [];

        return [$item, $fingerprint, $input];
    }

    public static function unchanged(User $actor, CatalogueReviewRequest $review, bool $lock = true): CatalogueVersion|CatalogueImportItem
    {
        [$target, $fingerprint] = self::target($actor,
            $review->catalogue_version_id === null ? 'import_item' : 'catalogue_version',
            $review->catalogue_version_id ?? $review->import_item_id, $lock, true);
        abort_unless(hash_equals($review->source_fingerprint, $fingerprint), 409,
            'The source changed after this review was requested. Request a review of the current content before accepting changes.');

        return $target;
    }

    public static function versionInput(CatalogueVersion $version): array
    {
        $input = $version->only(CatalogueMetadata::FIELDS);
        $correct = array_search(true, array_column($version->snapshot['options'] ?? [], 'is_correct'), true);
        foreach (['valid_from', 'valid_until', 'review_on'] as $field) {
            $input[$field] = $version->{$field}?->format('Y-m-d');
        }
        $input = array_replace($input, QuestionClassification::values($version),
            array_intersect_key($version->snapshot, array_flip(self::FIELDS)), [
                'prompt' => $version->prompt, 'answer_type' => $version->answer_type,
                'options' => array_column($version->snapshot['options'] ?? [], 'label'),
                'correct_option' => $correct === false ? null : $correct,
            ]);
        $input['prompt_image_ids'] = $version->media->where('kind', 'prompt')->pluck('id')->values()->all();
        $input['option_media_ids'] = $version->media->where('kind', 'option')
            ->mapWithKeys(fn ($image): array => [$image->position - 1 => $image->id])->all();

        return $input;
    }

    public static function images(CatalogueVersion|CatalogueImportItem $target): array
    {
        if (! $target instanceof CatalogueVersion) {
            return [];
        }
        $images = [];
        $bytes = 0;
        foreach ($target->media as $image) {
            if (! in_array($image->mime, ['image/jpeg', 'image/png', 'image/webp'], true)
                || $image->size_bytes > 2 * 1024 * 1024
                || ! Storage::disk(QuestionMedia::DISK)->exists($image->path)) {
                throw ValidationException::withMessages(['media' => 'Restore or remove invalid source graphics before starting AI review.']);
            }
            $content = Storage::disk(QuestionMedia::DISK)->get($image->path);
            $bytes += strlen($content);
            if ($bytes > 8 * 1024 * 1024 || ! hash_equals($image->sha256, hash('sha256', $content))) {
                throw ValidationException::withMessages(['media' => 'Source graphics must be unchanged and total at most 8 MiB for one AI review.']);
            }
            $images[] = ['label' => ($image->kind === 'prompt' ? 'Question image ' : 'Answer option image ').$image->position,
                'data_url' => 'data:'.$image->mime.';base64,'.base64_encode($content)];
        }

        return $images;
    }

    public static function prepareResult(User $actor, CatalogueReviewRequest $review, array $result): array
    {
        $source = $review->source_snapshot ?? [];
        $question = array_intersect_key($result['question'] ?? [], array_flip(self::FIELDS));
        foreach (['source', 'licence', 'copyright', 'access', 'supporting_references'] as $field) {
            $question[$field] = $source[$field] ?? null;
        }
        $question['access'] ??= 'free';
        unset($question['question_images'], $question['option_images'], $question['remove_option_images']);
        $question['prompt_image_ids'] = $source['prompt_image_ids'] ?? [];
        $sameOptions = ($question['answer_type'] ?? null) === ($source['answer_type'] ?? null)
            && ($question['options'] ?? []) === ($source['options'] ?? []);
        $question['option_media_ids'] = $sameOptions ? ($source['option_media_ids'] ?? []) : [];
        if (! $sameOptions && ! empty($source['option_media_ids'])) {
            $result['uncertainties'][] = 'The answer format or options changed. Original option graphics were not remapped automatically; review their meaning before acceptance.';
        }
        $result['question'] = $question;
        $result['uncertainties'] = array_values(array_unique($result['uncertainties'] ?? []));

        return $result;
    }

    public static function validationErrors(User $actor, CatalogueReviewRequest $review, array $question): array
    {
        try {
            $data = QuestionContent::validate($question);
            $version = $review->catalogue_version_id === null ? null : CatalogueVersion::find($review->catalogue_version_id);
            CatalogueMetadata::validate($actor, $question, $version);
            if ($data['answer_type'] === 'multiple_choice') {
                $images = $version?->media->where('kind', 'option')->keyBy('id') ?? collect();
                $prepared = [];
                foreach ($data['options'] as $index => $label) {
                    $image = $images->get(($question['option_media_ids'] ?? [])[$index] ?? null);
                    if (trim($label ?? '') !== '' || $image !== null) {
                        $prepared[$index] = ['label' => trim($label ?? ''), 'upload' => null,
                            'image' => $image?->only(['sha256'])];
                    }
                }
                QuestionContent::validateOptions($prepared, (int) $data['correct_option']);
            }

            return [];
        } catch (ValidationException $error) {
            return $error->errors();
        }
    }

    public static function requiresResolution(array $result): bool
    {
        if (! empty($result['uncertainties'])) {
            return true;
        }
        foreach ($result['findings'] ?? [] as $finding) {
            if (($finding['status'] ?? null) === 'uncertain') {
                return true;
            }
        }

        return false;
    }

    public static function hashInput(array $input): string
    {
        return hash('sha256', serialize(self::canonical($input)));
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return ['sha256' => QuestionMedia::digest($value), 'mime' => $value->getMimeType(), 'size' => $value->getSize()];
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
