<?php

namespace App\Http\Resources;

use App\Domain\Questions\CatalogueMetadata;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionClassification;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** These projections intentionally never serialize an Eloquent model or relation. */
final class CatalogueApiResources
{
    public static function page(LengthAwarePaginator $page, callable $project): JsonResponse
    {
        return response()->json([
            'data' => array_map($project, $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
            ],
            'links' => [
                'first' => $page->url(1), 'last' => $page->url($page->lastPage()),
                'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
            ],
        ]);
    }

    /** A write scope receives identifiers and concurrency metadata, never answers. */
    public static function versionReceipt(CatalogueVersion $version): array
    {
        return [
            'id' => $version->id, 'catalogue_item_id' => $version->catalogue_item_id,
            'revision' => $version->revision, 'status' => $version->status,
            'fingerprint' => ManageCatalogue::fingerprint($version),
            'links' => ['self' => route('api.v1.catalogue.questions.show', $version->id)],
        ];
    }

    public static function versionSummary(CatalogueVersion $version, User $actor): array
    {
        return [
            'id' => $version->id, 'catalogue_item_id' => $version->catalogue_item_id,
            'revision' => $version->revision, 'prompt' => $version->prompt,
            'answer_type' => $version->answer_type, 'category' => $version->category,
            'subcategory' => $version->subcategory, 'tags' => $version->tags,
            'difficulty' => $version->difficulty, 'language' => $version->language,
            'access' => $version->access, 'status' => $version->status,
            'locked' => QuestionCatalogue::locked($actor, $version),
            'owned' => $version->item->owner_id === $actor->id,
            'created_at' => $version->created_at?->toIso8601String(),
            'updated_at' => $version->updated_at?->toIso8601String(),
            'links' => ['self' => route('api.v1.catalogue.questions.show', $version->id)],
        ];
    }

    public static function versionDetail(CatalogueVersion $version, User $actor): array
    {
        $data = self::versionSummary($version, $actor);
        if ($data['locked']) {
            return $data;
        }
        foreach (CatalogueMetadata::FIELDS as $field) {
            $data[$field] = in_array($field, ['valid_from', 'valid_until', 'review_on'], true)
                ? $version->{$field}?->format('Y-m-d') : $version->{$field};
        }
        $data = array_replace($data, QuestionClassification::values($version));
        $snapshot = $version->snapshot;
        foreach (['exact_answer', 'alternative_answers', 'answer_mode', 'buzzer_delivery', 'time_limit_seconds', 'is_tiebreaker'] as $field) {
            $data[$field] = $snapshot[$field] ?? null;
        }
        $options = array_values($snapshot['options'] ?? []);
        $data['options'] = array_column($options, 'label');
        $data['correct_option'] = null;
        foreach ($options as $index => $option) {
            if ($option['is_correct']) {
                $data['correct_option'] = $index;
            }
        }
        $data['prompt_image_ids'] = $version->media->where('kind', 'prompt')->pluck('id')->values()->all();
        $optionMedia = $version->media->where('kind', 'option')->keyBy('position');
        $data['option_media_ids'] = array_map(fn (array $option): ?string => $optionMedia->get($option['position'])?->id, $options);
        $data['media'] = $version->media->map(fn ($media): array => [
            'id' => $media->id, 'kind' => $media->kind, 'position' => (int) $media->position,
            'mime' => $media->mime, 'size_bytes' => (int) $media->size_bytes,
            'url' => route('api.v1.catalogue.questions.media', [$version->id, $media->id]),
        ])->values()->all();
        $data['provenance'] = self::provenance($version->import_provenance ?? []);
        if ($data['owned']) {
            $data['fingerprint'] = ManageCatalogue::fingerprint($version);
        }

        return $data;
    }

    public static function batch(CatalogueImportBatch $batch): array
    {
        $data = [
            'id' => $batch->id, 'provider_id' => $batch->provider_id,
            'provider_version' => $batch->provider_version, 'status' => $batch->status,
            'requires_enrichment' => $batch->requires_enrichment,
        ];
        foreach (['requested_count', 'processed_count', 'valid_count', 'invalid_count', 'duplicate_count', 'imported_count', 'rejected_count'] as $field) {
            $data[$field] = $batch->{$field};
        }
        foreach (['started_at', 'completed_at', 'next_attempt_at', 'created_at', 'updated_at'] as $field) {
            $data[$field] = $batch->{$field}?->toIso8601String();
        }
        $data['error'] = $batch->error_code === null ? null : ['code' => $batch->error_code, 'message' => $batch->error_message];
        $data['links'] = [
            'self' => route('api.v1.imports.show', $batch->id),
            'items' => route('api.v1.imports.items.index', $batch->id),
        ];

        return $data;
    }

    public static function itemSummary(CatalogueImportItem $item): array
    {
        return [
            'id' => $item->id, 'batch_id' => $item->batch_id, 'position' => $item->position,
            'status' => $item->status, 'requires_enrichment' => $item->requires_enrichment,
            'duplicate_of_id' => $item->duplicate_of_id, 'catalogue_version_id' => $item->catalogue_version_id,
            'imported_at' => $item->imported_at?->toIso8601String(),
            'links' => ['self' => route('api.v1.imports.items.show', [$item->batch_id, $item->id])],
        ];
    }

    /** This answer-bearing projection is available only to the batch owner's read scope. */
    public static function itemDetail(CatalogueImportItem $item): array
    {
        return [
            ...self::itemSummary($item),
            'raw_payload' => $item->raw_payload,
            'candidate' => $item->candidate,
            'validation_errors' => $item->validation_errors,
            'provenance' => self::provenance($item->provenance ?? []),
        ];
    }

    private static function provenance(array $provenance): array
    {
        $data = [];
        foreach (['provider', 'provider_id', 'provider_version', 'source', 'source_url', 'licence', 'licence_url', 'source_difficulty'] as $field) {
            if (isset($provenance[$field]) && is_scalar($provenance[$field])) {
                $data[$field] = $provenance[$field];
            }
        }
        if (is_array($provenance['transformations'] ?? null)) {
            $data['transformations'] = array_values(array_filter($provenance['transformations'], is_scalar(...)));
        }

        return $data;
    }
}
