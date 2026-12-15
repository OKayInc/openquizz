<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueItem;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Records review intent; a configured AI review processor belongs to the next milestone. */
final class CatalogueReviews
{
    public const CHECKS = ['accuracy', 'question_type', 'category', 'wording', 'graphics', 'scoring', 'answering_time'];

    public function request(User $actor, CatalogueApiToken $token, array $input): CatalogueReviewRequest
    {
        $data = Validator::make($input, [
            'target_type' => ['required', Rule::in(['catalogue_version', 'import_item'])],
            'target_id' => ['required', 'uuid'],
            'checks' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:7'],
            'checks.*' => ['required', 'string', 'distinct', Rule::in(self::CHECKS)],
            'submission_key' => ['required', 'uuid'],
        ])->validate();
        $checks = $data['checks'] ?? self::CHECKS;
        sort($checks, SORT_STRING);
        $data['target_id'] = strtolower($data['target_id']);
        $data['submission_key'] = strtolower($data['submission_key']);
        $hash = hash('sha256', json_encode([$data['target_type'], $data['target_id'], $checks], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $token, $data, $checks, $hash): CatalogueReviewRequest {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);
            $token = CatalogueApiToken::query()->where('user_id', $actor->id)->findOrFail($token->id);
            abort_unless($token->isActive() && $token->permits('reviews:request'), 403);
            $existing = CatalogueReviewRequest::query()->where('user_id', $actor->id)
                ->where('submission_key', $data['submission_key'])->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409,
                    'This Idempotency-Key was already used for a different review request.');

                return $existing;
            }

            $version = null;
            $item = null;
            if ($data['target_type'] === 'catalogue_version') {
                $version = CatalogueVersion::query()->whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))
                    ->findOrFail($data['target_id']);
                CatalogueItem::query()->whereKey($version->catalogue_item_id)->lockForUpdate()->firstOrFail();
                $version = CatalogueVersion::query()->lockForUpdate()->findOrFail($version->id);
                abort_if($version->status === 'retired', 409, 'A retired version cannot request a new review.');
                $sourceHash = ManageCatalogue::fingerprint($version);
            } else {
                $item = CatalogueImportItem::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($data['target_id']);
                abort_unless(in_array($item->status, ['pending_ai', 'pending_review', 'invalid'], true), 409,
                    'Review an active staged item, or request a review of its promoted catalogue version.');
                $sourceHash = hash('sha256', serialize([$item->raw_payload, $item->candidate, $item->provenance]));
            }
            $pendingKey = hash('sha256', serialize([$actor->id, $data['target_type'], $data['target_id'], $sourceHash, $checks]));
            $pending = CatalogueReviewRequest::query()->where('pending_key', $pendingKey)->first();
            abort_if($pending !== null, 409, 'An identical review is already awaiting a provider. Reuse its original Idempotency-Key or view your review requests.');

            $review = new CatalogueReviewRequest;
            $review->user_id = $actor->id;
            $review->api_token_id = $token->id;
            $review->catalogue_version_id = $version?->id;
            $review->import_item_id = $item?->id;
            $review->status = 'awaiting_provider';
            $review->requested_checks = $checks;
            $review->source_fingerprint = $sourceHash;
            $review->pending_key = $pendingKey;
            $review->submission_key = $data['submission_key'];
            $review->request_hash = $hash;
            $review->save();
            AuditLog::record('catalogue.ai_review.requested', $actor);

            return $review;
        }, 3);
    }

    public static function receipt(CatalogueReviewRequest $review): array
    {
        return [
            'id' => $review->id, 'status' => $review->status,
            'target_type' => $review->catalogue_version_id === null ? 'import_item' : 'catalogue_version',
            'target_id' => $review->catalogue_version_id ?? $review->import_item_id,
            'checks' => $review->requested_checks,
            'processing_available' => false, 'result' => null,
            'message' => 'The request is saved. AI processing will be available when a review provider is configured in the AI review milestone.',
            'created_at' => $review->created_at?->toIso8601String(),
            'updated_at' => $review->updated_at?->toIso8601String(),
            'links' => ['self' => route('api.v1.review-requests.show', $review->id)],
        ];
    }
}
