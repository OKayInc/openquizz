<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\ReviewCatalogueProvider;
use App\Jobs\ProcessCatalogueReview;
use App\Jobs\ProcessCatalogueReviewGraphic;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueReviewCall;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueReviewSetting;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Requests record intent. Paid processing and human catalogue acceptance are separate actions. */
final class CatalogueReviews
{
    public const CHECKS = ['accuracy', 'question_type', 'category', 'wording', 'graphics', 'scoring', 'answering_time'];

    public const ACTIVE = ['queued', 'running', 'waiting', 'processing'];

    public function __construct(
        private CatalogueReviewSettings $settings,
        private CatalogueProviderRegistry $registry,
        private CatalogueApiTokens $tokens,
        private ManageCatalogue $catalogue,
    ) {}

    public function accept(User $actor, CatalogueReviewRequest $review, array $input): CatalogueVersion
    {
        return app(CatalogueReviewAcceptance::class)->accept($actor, $review, $input);
    }

    public function generateGraphic(User $actor, CatalogueReviewRequest $review, array $input, ?CatalogueApiToken $token = null): CatalogueReviewRequest
    {
        $data = Validator::make($input, ['prompt' => ['required', 'string', 'max:4000'], 'submission_key' => ['required', 'uuid']])->validate();
        $data['prompt'] = trim($data['prompt']);
        if ($data['prompt'] === '') {
            throw ValidationException::withMessages(['prompt' => 'Describe the useful graphic you want to generate.']);
        }
        $data['submission_key'] = strtolower($data['submission_key']);
        $hash = hash('sha256', $data['prompt']);

        return DB::transaction(function () use ($actor, $review, $token, $data, $hash): CatalogueReviewRequest {
            $actor = $this->actor($actor, true);
            $token = $this->credential($actor, $token, 'reviews:write');
            $review = CatalogueReviewRequest::query()->where('user_id', $actor->id)->findOrFail($review->id);
            [, $setting] = $this->settings->ready($review->provider_id, true, true);
            $review = $this->locked($actor, $review);
            abort_unless($review->status === 'complete', 409, 'Complete the review and inspect its graphic suggestion before generating an image.');
            CatalogueReviewContent::unchanged($actor, $review);
            if ($review->graphic_submission_key !== null) {
                abort_unless($review->graphic_submission_key === $data['submission_key'] && hash_equals($review->graphic_request_hash, $hash), 409,
                    'This review already has a graphic request. Reuse its original submission key or upload another image during acceptance.');
                if ($review->graphic_status === 'paused' || self::deliveryCanResume($review, true)) {
                    if ($review->graphic_saved_response === null) {
                        $this->sameSettings($review->graphic_provider_snapshot, $setting, true);
                        $this->allowActive($actor, $setting, $review->id, true);
                        $this->allowCall($actor, $setting, $review->id, true);
                    }
                    $review->graphic_origin = $token === null ? 'web' : 'api';
                    $review->graphic_token_id = $token?->id;
                    if ($review->graphic_status === 'paused') {
                        $review->graphic_status = 'queued';
                    }
                    $review->touch();
                    ProcessCatalogueReviewGraphic::dispatch($review->id)->afterCommit();
                }

                return $review;
            }
            $this->allowActive($actor, $setting, $review->id, true);
            $this->allowCall($actor, $setting, $review->id, true);
            $review->graphic_submission_key = $data['submission_key'];
            $review->graphic_request_hash = $hash;
            $review->graphic_prompt = $data['prompt'];
            $review->graphic_provider_snapshot = $this->snapshot($setting, true);
            $review->graphic_origin = $token === null ? 'web' : 'api';
            $review->graphic_token_id = $token?->id;
            $review->graphic_status = 'queued';
            $review->save();
            ProcessCatalogueReviewGraphic::dispatch($review->id)->afterCommit();
            AuditLog::record('catalogue.ai_review.graphic_requested', $actor);

            return $review;
        }, 3);
    }

    public static function receipt(CatalogueReviewRequest $review): array
    {
        $setting = CatalogueReviewSetting::query()->where('provider_id', $review->provider_id)->first();

        return [
            'id' => $review->id, 'status' => $review->status, 'provider_id' => $review->provider_id,
            'target_type' => $review->catalogue_version_id === null ? 'import_item' : 'catalogue_version',
            'target_id' => $review->catalogue_version_id ?? $review->import_item_id,
            'checks' => $review->requested_checks,
            'processing_available' => $setting?->enabled && $setting?->model !== null && $setting?->getRawOriginal('api_key') !== null,
            'result' => null, 'result_available' => $review->result !== null,
            'message' => match ($review->status) {
                'awaiting_provider' => 'The request is saved. Start paid review explicitly after a review provider is configured.',
                'complete' => 'AI suggestions are ready for human review. No question has been accepted or published.',
                'accepted' => 'A human accepted a private catalogue revision. Global publication remains a separate review.',
                default => 'Review status is recorded. Read the authorized result or open the review page for available actions.',
            },
            'attempts' => $review->attempts, 'usage' => $review->usage,
            'error_code' => $review->error_code, 'error_message' => $review->error_message,
            'graphic_status' => $review->graphic_status, 'graphic_usage' => $review->graphic_usage,
            'graphic_error_code' => $review->graphic_error_code, 'graphic_error_message' => $review->graphic_error_message,
            'accepted_version_id' => $review->accepted_version_id,
            'created_at' => $review->created_at?->toIso8601String(), 'updated_at' => $review->updated_at?->toIso8601String(),
            'completed_at' => $review->completed_at?->toIso8601String(),
            'links' => ['self' => route('api.v1.review-requests.show', $review->id)],
        ];
    }

    /** Transports must additionally require source-read scope before returning these answers. */
    public function details(User $actor, CatalogueReviewRequest $review): array
    {
        $review = $this->find($actor, $review->id);
        $result = $review->result ?? [];

        return self::receipt($review) + [
            'source' => $review->source_snapshot ?? [], 'proposal' => $result['question'] ?? null,
            'findings' => $result['findings'] ?? [], 'evidence' => $result['evidence'] ?? [],
            'uncertainties' => $result['uncertainties'] ?? [], 'graphic_brief' => $result['graphic_brief'] ?? null,
            'validation_errors' => $review->validation_errors ?? [], 'reference_text' => $review->reference_text,
            'source_fingerprint' => $review->source_fingerprint,
            'requires_resolution' => CatalogueReviewContent::requiresResolution($result), 'resolution_notes' => $review->resolution_notes,
            'graphic' => ['status' => $review->graphic_status, 'available' => $review->graphic_status === 'complete' && $review->graphic_path !== null,
                'mime' => $review->graphic_mime, 'size_bytes' => $review->graphic_size_bytes, 'prompt' => $review->graphic_prompt],
        ];
    }

    public function actor(User $actor, bool $lock = false): User
    {
        $query = User::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        $actor = $query->findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);

        return $actor;
    }

    public function credential(User $actor, ?CatalogueApiToken $token, string $scope): ?CatalogueApiToken
    {
        if ($token === null) {
            return null;
        }
        $token = CatalogueApiToken::query()->where('user_id', $actor->id)->findOrFail($token->id);
        abort_unless($this->tokens->permitsWork($token, $scope), 403);

        return $token;
    }

    public function originCredential(User $actor, CatalogueReviewRequest $review, bool $graphic = false): void
    {
        $id = $graphic ? $review->graphic_token_id : $review->execution_token_id;
        $origin = $graphic ? $review->graphic_origin : $review->origin;
        $token = $id === null ? null : CatalogueApiToken::find($id);
        abort_if($origin === 'api' && $token === null, 403);
        $this->credential($actor, $token, 'reviews:write');
    }

    public function sameSettings(array $snapshot, CatalogueReviewSetting $setting, bool $graphic = false): void
    {
        abort_unless(($snapshot['model'] ?? null) === ($graphic ? $setting->image_model : $setting->model), 409,
            'The configured model changed. Restore the original model or submit a new explicit review request.');
        if (! $graphic) {
            abort_unless(($snapshot['max_output_tokens'] ?? 0) <= $setting->max_output_tokens
                && ($snapshot['web_search_enabled'] ?? false) === $setting->web_search_enabled, 409,
                'Review token or search settings changed. Restore the original limits or submit a new explicit review request.');
        }
    }

    public function allowCall(User $actor, CatalogueReviewSetting $setting, ?string $currentId = null, bool $graphic = false): void
    {
        $calls = CatalogueReviewCall::query()->where('provider_id', $setting->provider_id)
            ->where('started_at', '>=', now()->subDay())->lockForUpdate()->get(['id', 'user_id']);
        $reserved = $this->reservations($setting, $currentId, $graphic);
        if ($calls->count() + count($reserved) >= $setting->daily_request_limit) {
            throw ValidationException::withMessages(['review' => 'The review provider’s call allowance for the past 24 hours is reserved or used.']);
        }
        if ($calls->where('user_id', $actor->id)->count() + count(array_filter($reserved, fn ($id) => $id === $actor->id)) >= $setting->author_daily_request_limit) {
            throw ValidationException::withMessages(['review' => 'Your review and image call allowance for the past 24 hours is reserved or used.']);
        }
    }

    private function allowActive(User $actor, CatalogueReviewSetting $setting, string $currentId, bool $graphic = false): void
    {
        $active = 0;
        $rows = CatalogueReviewRequest::query()->where('user_id', $actor->id)->where('provider_id', $setting->provider_id)
            ->where(fn ($query) => $query->whereIn('status', self::ACTIVE)->orWhereIn('graphic_status', self::ACTIVE))
            ->lockForUpdate()->get();
        foreach ($rows as $row) {
            $active += in_array($row->status, self::ACTIVE, true) && ! ($row->id === $currentId && ! $graphic) ? 1 : 0;
            $active += in_array($row->graphic_status, self::ACTIVE, true) && ! ($row->id === $currentId && $graphic) ? 1 : 0;
        }
        if ($active >= $setting->max_active_requests) {
            throw ValidationException::withMessages(['review' => 'Finish or cancel active review or graphic work before starting another request.']);
        }
    }

    private function reservations(CatalogueReviewSetting $setting, ?string $currentId, bool $graphic): array
    {
        $rows = CatalogueReviewRequest::query()->where('provider_id', $setting->provider_id)
            ->where(fn ($query) => $query->whereIn('status', self::ACTIVE)->orWhereIn('graphic_status', self::ACTIVE))
            ->lockForUpdate()->get(['id', 'user_id', 'status', 'attempts', 'graphic_status', 'graphic_attempts']);
        $reserved = [];
        foreach ($rows as $row) {
            if ($row->attempts === 0 && in_array($row->status, self::ACTIVE, true) && ! ($row->id === $currentId && ! $graphic)) {
                $reserved[] = $row->user_id;
            }
            if ($row->graphic_attempts === 0 && in_array($row->graphic_status, self::ACTIVE, true) && ! ($row->id === $currentId && $graphic)) {
                $reserved[] = $row->user_id;
            }
        }

        return $reserved;
    }

    private function locked(User $actor, CatalogueReviewRequest $review): CatalogueReviewRequest
    {
        return CatalogueReviewRequest::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($review->id);
    }

    private function snapshot(CatalogueReviewSetting $setting, bool $graphic = false): array
    {
        return ['model' => $graphic ? $setting->image_model : $setting->model,
            'max_output_tokens' => $setting->max_output_tokens, 'web_search_enabled' => $setting->web_search_enabled];
    }

    public static function deliveryCanResume(CatalogueReviewRequest $review, bool $graphic = false): bool
    {
        $status = $graphic ? $review->graphic_status : $review->status;
        $next = $graphic ? $review->graphic_next_attempt_at : $review->next_attempt_at;

        return in_array($status, self::ACTIVE, true) && $review->updated_at?->lessThanOrEqualTo(now()->subMinutes(2)) && ! $next?->isFuture();
    }

    public function process(string $id): ?int
    {
        return app(CatalogueReviewProcessing::class)->process($id);
    }

    public function processGraphic(string $id): ?int
    {
        return app(CatalogueReviewProcessing::class)->process($id, true);
    }

    public function interrupted(string $id, bool $graphic = false): void
    {
        app(CatalogueReviewProcessing::class)->interrupted($id, $graphic);
    }

    public function query(User $actor): Builder
    {
        $this->actor($actor);

        return CatalogueReviewRequest::query()->where('user_id', $actor->id);
    }

    public function find(User $actor, string $id): CatalogueReviewRequest
    {
        return $this->query($actor)->findOrFail($id);
    }

    public function request(User $actor, ?CatalogueApiToken $token, array $input): CatalogueReviewRequest
    {
        $data = Validator::make($input + ['provider_id' => 'openai'], [
            'target_type' => ['required', Rule::in(['catalogue_version', 'import_item'])],
            'target_id' => ['required', 'uuid'], 'provider_id' => ['required', 'string', 'max:50'],
            'reference_text' => ['nullable', 'string', 'max:12000'],
            'checks' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:7'],
            'checks.*' => ['required', 'string', 'distinct', Rule::in(self::CHECKS)],
            'submission_key' => ['required', 'uuid'],
        ])->validate();
        abort_unless($this->registry->get($data['provider_id']) instanceof ReviewCatalogueProvider, 422, 'Choose a registered review provider.');
        $checks = $data['checks'] ?? self::CHECKS;
        sort($checks, SORT_STRING);
        $data['target_id'] = strtolower($data['target_id']);
        $data['submission_key'] = strtolower($data['submission_key']);
        $data['reference_text'] = trim($data['reference_text'] ?? '');
        $identity = [$data['target_type'], $data['target_id'], $checks];
        // Keep older idempotency keys valid when no new options were supplied.
        if ($data['provider_id'] !== 'openai' || $data['reference_text'] !== '') {
            $identity[] = [$data['provider_id'], $data['reference_text']];
        }
        $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $token, $data, $checks, $hash, $identity): CatalogueReviewRequest {
            $actor = $this->actor($actor, true);
            $token = $this->credential($actor, $token, 'reviews:request');
            $existing = CatalogueReviewRequest::query()->where('user_id', $actor->id)
                ->where('submission_key', $data['submission_key'])->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409,
                    'This Idempotency-Key was already used for a different review request.');

                return $existing;
            }
            [$target, $sourceHash, $source] = CatalogueReviewContent::target($actor, $data['target_type'], $data['target_id'], true);
            $pendingIdentity = [$actor->id, $data['target_type'], $data['target_id'], $sourceHash, $checks];
            if (isset($identity[3])) {
                $pendingIdentity[] = $identity[3];
            }
            $pendingKey = hash('sha256', serialize($pendingIdentity));
            abort_if(CatalogueReviewRequest::query()->where('pending_key', $pendingKey)->exists(), 409,
                'An identical review is already pending. Reuse its original Idempotency-Key or view your review requests.');
            $review = new CatalogueReviewRequest;
            $review->user_id = $actor->id;
            $review->api_token_id = $token?->id;
            $review->provider_id = $data['provider_id'];
            $review->catalogue_version_id = $target instanceof CatalogueVersion ? $target->id : null;
            $review->import_item_id = $target instanceof CatalogueImportItem ? $target->id : null;
            $review->status = 'awaiting_provider';
            $review->requested_checks = $checks;
            $review->reference_text = $data['reference_text'] === '' ? null : $data['reference_text'];
            $review->source_snapshot = $source;
            $review->source_fingerprint = $sourceHash;
            $review->pending_key = $pendingKey;
            $review->submission_key = $data['submission_key'];
            $review->request_hash = $hash;
            $review->save();
            AuditLog::record('catalogue.ai_review.requested', $actor);

            return $review;
        }, 3);
    }

    public function start(User $actor, CatalogueReviewRequest $review, ?CatalogueApiToken $token = null): CatalogueReviewRequest
    {
        return DB::transaction(function () use ($actor, $review, $token): CatalogueReviewRequest {
            $actor = $this->actor($actor, true);
            $token = $this->credential($actor, $token, 'reviews:write');
            $review = CatalogueReviewRequest::query()->where('user_id', $actor->id)->findOrFail($review->id);
            [, $setting] = $this->settings->ready($review->provider_id, true);
            $review = $this->locked($actor, $review);
            if (in_array($review->status, ['complete', 'accepted'], true)) {
                return $review;
            }
            if (in_array($review->status, self::ACTIVE, true)) {
                if (self::deliveryCanResume($review)) {
                    $review->origin = $token === null ? 'web' : 'api';
                    $review->execution_token_id = $token?->id;
                    $review->touch();
                    ProcessCatalogueReview::dispatch($review->id)->afterCommit();
                }

                return $review;
            }
            abort_unless(in_array($review->status, ['awaiting_provider', 'paused'], true), 409,
                'Start a saved request or resume paused work. A failed or uncertain provider outcome requires a new explicit review request.');
            $target = CatalogueReviewContent::unchanged($actor, $review);
            if ($review->source_snapshot === null) {
                $review->source_snapshot = $target instanceof CatalogueVersion ? CatalogueReviewContent::versionInput($target) : $target->candidate;
            }
            if ($review->saved_response === null) {
                if ($review->provider_snapshot !== null) {
                    $this->sameSettings($review->provider_snapshot, $setting);
                }
                $this->allowActive($actor, $setting, $review->id);
                $this->allowCall($actor, $setting, $review->id);
                CatalogueReviewContent::images($target);
                $review->provider_snapshot ??= $this->snapshot($setting);
            }
            $review->origin = $token === null ? 'web' : 'api';
            $review->execution_token_id = $token?->id;
            $review->status = 'queued';
            $review->error_code = null;
            $review->error_message = null;
            $review->next_attempt_at = null;
            $review->save();
            ProcessCatalogueReview::dispatch($review->id)->afterCommit();
            AuditLog::record('catalogue.ai_review.started', $actor);

            return $review;
        }, 3);
    }

    public function cancel(User $actor, CatalogueReviewRequest $review, ?CatalogueApiToken $token = null): CatalogueReviewRequest
    {
        return DB::transaction(function () use ($actor, $review, $token): CatalogueReviewRequest {
            $actor = $this->actor($actor, true);
            $this->credential($actor, $token, 'reviews:write');
            $review = $this->locked($actor, $review);
            abort_if($review->status === 'running' || $review->graphic_status === 'running', 409,
                'A provider call in progress cannot be cancelled. Wait for its result before changing this review.');
            if ($review->status === 'cancelled') {
                return $review;
            }
            if ($review->status === 'complete' && in_array($review->graphic_status, ['queued', 'waiting', 'paused'], true)) {
                $review->graphic_status = 'cancelled';
                $review->graphic_next_attempt_at = null;
                $review->graphic_completed_at = now();
            } else {
                abort_unless(in_array($review->status, ['awaiting_provider', 'queued', 'waiting', 'paused'], true), 409,
                    'Only saved, queued, waiting or paused review work can be cancelled.');
                $review->status = 'cancelled';
                $review->pending_key = null;
                $review->next_attempt_at = null;
                $review->completed_at = now();
            }
            $review->save();
            AuditLog::record('catalogue.ai_review.cancelled', $actor);

            return $review;
        }, 3);
    }

    public function reject(User $actor, CatalogueReviewRequest $review): CatalogueReviewRequest
    {
        return DB::transaction(function () use ($actor, $review): CatalogueReviewRequest {
            $actor = $this->actor($actor, true);
            $review = $this->locked($actor, $review);
            abort_if($review->status === 'accepted' || $review->status === 'running' || $review->graphic_status === 'running', 409,
                'An accepted review or a provider call in progress cannot be rejected.');
            if ($review->status !== 'rejected') {
                $review->status = 'rejected';
                $review->pending_key = null;
                $review->next_attempt_at = null;
                $review->completed_at = now();
                if (in_array($review->graphic_status, self::ACTIVE, true) || $review->graphic_status === 'paused') {
                    $review->graphic_status = 'cancelled';
                    $review->graphic_next_attempt_at = null;
                }
                $review->save();
                AuditLog::record('catalogue.ai_review.rejected', $actor);
            }

            return $review;
        }, 3);
    }
}
