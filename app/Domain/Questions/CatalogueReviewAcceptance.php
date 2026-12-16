<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** The web reviewer explicitly accepts a validated new private revision. */
final class CatalogueReviewAcceptance
{
    public function __construct(private CatalogueReviews $reviews, private ManageCatalogue $catalogue) {}

    public function accept(User $actor, CatalogueReviewRequest $review, array $input): CatalogueVersion
    {
        $data = Validator::make($input, [
            'source_fingerprint' => ['required', 'string', 'size:64'],
            'submission_key' => ['required', 'uuid'], 'acknowledge_accuracy' => ['required', 'accepted'],
            'include_generated_graphic' => ['sometimes', 'boolean'],
            'resolution_notes' => ['nullable', 'string', 'max:4000'],
        ])->validate();
        $data['submission_key'] = strtolower($data['submission_key']);
        $fields = array_intersect_key($input, array_flip(CatalogueReviewContent::FIELDS));
        $hash = CatalogueReviewContent::hashInput([$fields, $data]);
        $written = [];
        $temporary = [];
        try {
            $version = DB::transaction(function () use ($actor, $review, $data, $fields, $hash, &$written, &$temporary): CatalogueVersion {
                $actor = $this->reviews->actor($actor, true);
                $review = CatalogueReviewRequest::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($review->id);
                if ($review->status === 'accepted') {
                    abort_unless($review->acceptance_key === $data['submission_key'] && hash_equals($review->acceptance_hash, $hash), 409,
                        'This review was already accepted. Open the saved revision before making another change.');

                    return CatalogueVersion::query()->whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))
                        ->findOrFail($review->accepted_version_id);
                }
                abort_unless($review->status === 'complete' && $review->result !== null, 409, 'Complete AI processing before accepting this review.');
                abort_if($review->graphic_status === 'running', 409, 'Wait for the image call to finish before accepting this review.');
                abort_unless(hash_equals($review->source_fingerprint, $data['source_fingerprint']), 409, 'Reload the review before accepting it.');
                $target = CatalogueReviewContent::unchanged($actor, $review);
                if ($target instanceof CatalogueImportItem && ($target->requires_enrichment || $target->batch->requires_enrichment)) {
                    abort_unless(in_array('accuracy', $review->requested_checks, true), 409,
                        'This source requires an accuracy review. Request that check before accepting it into the catalogue.');
                }
                if (CatalogueReviewContent::requiresResolution($review->result) && trim($data['resolution_notes'] ?? '') === '') {
                    throw ValidationException::withMessages(['resolution_notes' => 'Explain how you resolved the review’s remaining uncertainty before accepting this question.']);
                }
                $payload = $fields + ['submission_key' => $data['submission_key']];
                $previous = $target instanceof CatalogueVersion ? $target : null;
                if ($previous !== null) {
                    $payload['fingerprint'] = $review->source_fingerprint;
                }
                if ($data['include_generated_graphic'] ?? false) {
                    abort_unless($review->graphic_status === 'complete' && $review->graphic_path !== null, 409, 'Generate and inspect a graphic before attaching it.');
                    $payload['question_images'] = array_merge($payload['question_images'] ?? [], [$this->graphicUpload($review, $temporary)]);
                }
                $saved = $this->catalogue->save($actor, $previous, $payload);
                abort_unless($saved->wasRecentlyCreated, 409,
                    'This submission key already belongs to another catalogue save. Reload the review form before accepting it.');
                if ($saved->wasRecentlyCreated) {
                    $written = array_merge($written, $saved->media()->pluck('path')->all());
                }
                $this->recordAcceptance($actor, $review, $target, $saved, $data, $hash);

                return $saved;
            }, 3);
            QuestionMedia::remove(array_diff($written, $version->media()->pluck('path')->all()));

            return $version;
        } catch (Throwable $error) {
            QuestionMedia::remove($written);
            throw $error;
        } finally {
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function recordAcceptance(User $actor, CatalogueReviewRequest $review, CatalogueVersion|CatalogueImportItem $target, CatalogueVersion $saved, array $data, string $hash): void
    {
        $provenance = $target instanceof CatalogueVersion ? ($target->import_provenance ?? []) : ($target->provenance ?? []);
        $provenance['ai_review'] = [
            'id' => $review->id, 'source_fingerprint' => $review->source_fingerprint,
            'previous_review_id' => $provenance['ai_review']['id'] ?? null,
            'provider_id' => $review->provider_id, 'model' => $review->model,
            'checks' => $review->requested_checks, 'evidence' => $review->result['evidence'] ?? [],
            'uncertainties' => $review->result['uncertainties'] ?? [], 'resolution_notes' => $data['resolution_notes'] ?? null,
            'accepted_by' => $actor->id, 'accepted_at' => now()->toIso8601String(),
            'accuracy' => 'human_accepted',
            'graphic' => ($data['include_generated_graphic'] ?? false)
                ? ['model' => $review->graphic_model, 'sha256' => $review->graphic_sha256, 'origin' => 'ai_generated'] : null,
        ];
        $saved->import_provenance = $provenance;
        $saved->save();
        if ($target instanceof CatalogueImportItem) {
            $target->enrichment = ['review_request_id' => $review->id, 'accepted_by' => $actor->id,
                'accepted_at' => now()->toIso8601String(), 'catalogue_version_id' => $saved->id];
            $target->status = 'imported';
            $target->catalogue_version_id = $saved->id;
            $target->imported_at = now();
            $target->save();
            CatalogueImportBatch::query()->whereKey($target->batch_id)->increment('imported_count');
        }
        $review->accepted_version_id = $saved->id;
        $review->accepted_by = $actor->id;
        $review->accepted_at = now();
        $review->acceptance_key = $data['submission_key'];
        $review->acceptance_hash = $hash;
        $review->resolution_notes = $data['resolution_notes'] ?? null;
        $review->status = 'accepted';
        $review->pending_key = null;
        if (in_array($review->graphic_status, CatalogueReviews::ACTIVE, true) || $review->graphic_status === 'paused') {
            $review->graphic_status = 'cancelled';
        }
        $review->save();
        AuditLog::record('catalogue.ai_review.accepted', $actor);
    }

    private function graphicUpload(CatalogueReviewRequest $review, array &$temporary): UploadedFile
    {
        abort_unless(Storage::disk(QuestionMedia::DISK)->exists($review->graphic_path), 409, 'The review graphic is missing. Restore it or accept without it.');
        $bytes = Storage::disk(QuestionMedia::DISK)->get($review->graphic_path);
        abort_unless(hash_equals($review->graphic_sha256, hash('sha256', $bytes)), 409, 'The review graphic changed. Restore it or accept without it.');
        $path = tempnam(sys_get_temp_dir(), 'openquizz-review-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare the reviewed graphic.');
        }
        $temporary[] = $path;
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Unable to prepare the reviewed graphic.');
        }

        return new UploadedFile($path, 'review-graphic', $review->graphic_mime, null, true);
    }
}
