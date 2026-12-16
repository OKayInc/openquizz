<?php

namespace App\Domain\Questions;

use App\Domain\Questions\Providers\GenerationFailure;
use App\Domain\Questions\Providers\ReviewGraphicResult;
use App\Domain\Questions\Providers\ReviewResult;
use App\Models\CatalogueReviewCall;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueReviewSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

/** Paid attempts are recorded first; successful output is saved before local processing. */
final class CatalogueReviewProcessing
{
    public function __construct(private CatalogueReviews $reviews, private CatalogueReviewSettings $settings) {}

    private function saveReviewResponse(string $id, string $callId, ReviewResult $result): void
    {
        $this->saveResponse($id, $callId, $result->toArray(), $result->model, $result->usage, false);
    }

    private function saveGraphicResponse(string $id, string $callId, ReviewGraphicResult $result): void
    {
        $size = @getimagesizefromstring($result->bytes);
        if (strlen($result->bytes) > 2 * 1024 * 1024 || $size === false || $size[0] > 4096 || $size[1] > 4096
            || ! in_array($size['mime'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ($size['mime'] ?? null) !== $result->mimeType) {
            throw new GenerationFailure('invalid_graphic', 'The provider did not return an acceptable raster image.', usage: $result->usage);
        }
        $this->saveResponse($id, $callId, [
            'base64' => base64_encode($result->bytes), 'mime' => $result->mimeType, 'model' => $result->model,
            'response_id' => $result->responseId, 'usage' => $result->usage, 'revised_prompt' => $result->revisedPrompt,
        ], $result->model, $result->usage, true);
    }

    private function saveResponse(string $id, string $callId, array $response, string $model, array $usage, bool $graphic): void
    {
        $prefix = $graphic ? 'graphic_' : '';
        DB::transaction(function () use ($id, $callId, $response, $model, $usage, $prefix): void {
            $review = CatalogueReviewRequest::query()->lockForUpdate()->findOrFail($id);
            $review->{$prefix.'saved_response'} = $response;
            $review->{$prefix.'model'} = $model;
            $review->{$prefix.'usage'} = $usage;
            $review->{$prefix.'status'} = 'processing';
            $review->save();
            CatalogueReviewCall::query()->whereKey($callId)->where('review_request_id', $id)->update([
                'status' => 'succeeded', 'usage' => json_encode($usage), 'finished_at' => now(),
            ]);
        }, 3);
    }

    private function finishReview(string $id): void
    {
        $source = CatalogueReviewRequest::findOrFail($id);
        DB::transaction(function () use ($source): void {
            $actor = $this->reviews->actor(User::findOrFail($source->user_id), true);
            $this->settings->ready($source->provider_id, true);
            $review = CatalogueReviewRequest::query()->lockForUpdate()->findOrFail($source->id);
            if ($review->status === 'complete') {
                return;
            }
            $this->reviews->originCredential($actor, $review);
            abort_unless(in_array($review->status, CatalogueReviews::ACTIVE, true) && $review->saved_response !== null, 409);
            CatalogueReviewContent::unchanged($actor, $review);
            $result = CatalogueReviewContent::prepareResult($actor, $review, $review->saved_response);
            $review->validation_errors = CatalogueReviewContent::validationErrors($actor, $review, $result['question']);
            $review->result = $result;
            $review->status = 'complete';
            $review->completed_at = now();
            $review->error_code = null;
            $review->error_message = null;
            $review->save();
        }, 3);
    }

    private function storeGraphic(string $id): void
    {
        $source = CatalogueReviewRequest::findOrFail($id);
        $written = [];
        $temporary = [];
        try {
            $path = DB::transaction(function () use ($source, &$written, &$temporary): string {
                $actor = $this->reviews->actor(User::findOrFail($source->user_id), true);
                $this->settings->ready($source->provider_id, true, true);
                $review = CatalogueReviewRequest::query()->lockForUpdate()->findOrFail($source->id);
                if ($review->graphic_status === 'complete' && $review->graphic_path !== null) {
                    return $review->graphic_path;
                }
                $this->reviews->originCredential($actor, $review, true);
                abort_unless($review->status === 'complete' && in_array($review->graphic_status, CatalogueReviews::ACTIVE, true)
                    && $review->graphic_saved_response !== null, 409);
                CatalogueReviewContent::unchanged($actor, $review);
                $response = $review->graphic_saved_response;
                $bytes = base64_decode($response['base64'], true);
                if ($bytes === false) {
                    throw new RuntimeException('The saved graphic could not be decoded.');
                }
                $temp = tempnam(sys_get_temp_dir(), 'openquizz-graphic-');
                if ($temp === false) {
                    throw new RuntimeException('The generated graphic could not be prepared.');
                }
                $temporary[] = $temp;
                if (file_put_contents($temp, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('The generated graphic could not be prepared.');
                }
                $upload = new UploadedFile($temp, 'review-graphic', $response['mime'], null, true);
                Validator::make(['image' => $upload], ['image' => ['required', ...QuestionMedia::rules()]])->validate();
                $image = QuestionMedia::store($upload, $written);
                $review->graphic_path = $image['path'];
                $review->graphic_mime = $image['mime'];
                $review->graphic_size_bytes = $image['size_bytes'];
                $review->graphic_sha256 = $image['sha256'];
                $review->graphic_status = 'complete';
                $review->graphic_completed_at = now();
                $review->graphic_error_code = null;
                $review->graphic_error_message = null;
                $review->save();

                return $image['path'];
            }, 3);
            QuestionMedia::remove(array_diff($written, [$path]));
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

    private function providerFailed(string $id, string $callId, GenerationFailure $error, bool $graphic): ?int
    {
        $prefix = $graphic ? 'graphic_' : '';

        return DB::transaction(function () use ($id, $callId, $error, $graphic, $prefix): ?int {
            $review = CatalogueReviewRequest::query()->lockForUpdate()->findOrFail($id);
            $delay = $error->retryAfter !== null && ! $error->outcomeUnknown && $review->{$prefix.'attempts'} < 3
                ? max(1, min(300, $error->retryAfter)) : null;
            $review->{$prefix.'status'} = $error->outcomeUnknown ? 'outcome_unknown' : ($delay === null ? 'failed' : 'waiting');
            $review->{$prefix.'error_code'} = $error->errorCode;
            $review->{$prefix.'error_message'} = mb_substr($error->getMessage(), 0, 500);
            $review->{$prefix.'usage'} = $error->usage === [] ? null : $error->usage;
            $review->{$prefix.'next_attempt_at'} = $delay === null ? null : now()->addSeconds($delay);
            $review->{$prefix.'completed_at'} = $delay === null ? now() : null;
            if (! $graphic && $delay === null) {
                $review->pending_key = null;
            }
            $review->save();
            CatalogueReviewCall::query()->whereKey($callId)->where('review_request_id', $id)->update([
                'status' => $error->outcomeUnknown ? 'outcome_unknown' : 'failed',
                'error_code' => $error->errorCode, 'finished_at' => now(),
                'usage' => $error->usage === [] ? null : json_encode($error->usage),
            ]);

            return $delay;
        }, 3);
    }

    public function interrupted(string $id, bool $graphic = false): void
    {
        $prefix = $graphic ? 'graphic_' : '';
        DB::transaction(function () use ($id, $graphic, $prefix): void {
            $review = CatalogueReviewRequest::query()->lockForUpdate()->find($id);
            if ($review === null || ! in_array($review->{$prefix.'status'}, CatalogueReviews::ACTIVE, true)) {
                return;
            }
            $callStarted = $graphic ? $review->graphic_started_at : $review->call_started_at;
            if ($review->{$prefix.'status'} === 'running' && $callStarted !== null && $review->{$prefix.'saved_response'} === null) {
                $this->markUnknown($review, $graphic);

                return;
            }
            $review->{$prefix.'status'} = 'paused';
            $review->{$prefix.'error_code'} = 'processing_paused';
            $review->{$prefix.'error_message'} = $review->{$prefix.'saved_response'} !== null
                ? 'A provider response is saved. Check account access, source changes and provider availability, then resume without another provider call.'
                : 'Processing paused before a provider call. Check account access, source changes, provider settings and call allowances before resuming.';
            $review->{$prefix.'next_attempt_at'} = null;
            $review->save();
        }, 3);
    }

    private function markUnknown(CatalogueReviewRequest $review, bool $graphic): void
    {
        $prefix = $graphic ? 'graphic_' : '';
        $review->{$prefix.'status'} = 'outcome_unknown';
        $review->{$prefix.'error_code'} = 'outcome_unknown';
        $review->{$prefix.'error_message'} = 'The provider may have received this request. It will not be sent again automatically. Inspect provider usage before explicitly requesting new work.';
        $review->{$prefix.'next_attempt_at'} = null;
        $review->{$prefix.'completed_at'} = now();
        if (! $graphic) {
            $review->pending_key = null;
        }
        $review->save();
        CatalogueReviewCall::query()->where('review_request_id', $review->id)->where('kind', $graphic ? 'graphic' : 'review')->where('status', 'started')
            ->update(['status' => 'outcome_unknown', 'error_code' => 'outcome_unknown', 'finished_at' => now()]);
    }

    public function process(string $id, bool $graphic = false): ?int
    {
        $lock = Cache::lock('catalogue-review:'.$id, 90);
        if (! $lock->get()) {
            return 5;
        }
        try {
            $work = $this->prepare($id, $graphic);
            if ($work === null) {
                return null;
            }
            if (isset($work['delay'])) {
                return $work['delay'];
            }
            if (isset($work['call'])) {
                try {
                    if ($graphic) {
                        $result = $work['provider']->generateGraphic($work['review']->graphic_prompt, $work['settings'], $work['call']->id);
                        $this->saveGraphicResponse($id, $work['call']->id, $result);
                    } else {
                        $result = $work['provider']->review($work['context'], $work['settings'], $work['call']->id);
                        $this->saveReviewResponse($id, $work['call']->id, $result);
                    }
                } catch (GenerationFailure $error) {
                    return $this->providerFailed($id, $work['call']->id, $error, $graphic);
                } catch (Throwable) {
                    $this->interrupted($id, $graphic);

                    return null;
                }
            }
            $graphic ? $this->storeGraphic($id) : $this->finishReview($id);
        } catch (Throwable) {
            $this->interrupted($id, $graphic);
        } finally {
            $lock->release();
        }

        return null;
    }

    private function prepare(string $id, bool $graphic): ?array
    {
        $source = CatalogueReviewRequest::find($id);
        $prefix = $graphic ? 'graphic_' : '';
        if ($source === null || ! in_array($source->{$prefix.'status'}, CatalogueReviews::ACTIVE, true)) {
            return null;
        }

        return DB::transaction(function () use ($source, $graphic, $prefix): ?array {
            $actor = $this->reviews->actor(User::findOrFail($source->user_id), true);
            CatalogueReviewSetting::query()->where('provider_id', $source->provider_id)->lockForUpdate()->firstOrFail();
            $review = CatalogueReviewRequest::query()->lockForUpdate()->findOrFail($source->id);
            if (! in_array($review->{$prefix.'status'}, CatalogueReviews::ACTIVE, true)) {
                return null;
            }
            $this->reviews->originCredential($actor, $review, $graphic);
            if ($graphic) {
                abort_unless($review->status === 'complete', 409);
            }
            if ($review->{$prefix.'saved_response'} !== null) {
                return ['review' => $review];
            }
            $callStarted = $graphic ? $review->graphic_started_at : $review->call_started_at;
            if ($review->{$prefix.'status'} === 'running' && $callStarted !== null) {
                $this->markUnknown($review, $graphic);

                return null;
            }
            if ($review->{$prefix.'next_attempt_at'}?->isFuture()) {
                return ['delay' => max(1, (int) now()->diffInSeconds($review->{$prefix.'next_attempt_at'}))];
            }
            [$provider, $setting] = $this->settings->ready($review->provider_id, true, $graphic);
            $snapshot = $review->{$prefix.'provider_snapshot'};
            $this->reviews->sameSettings($snapshot, $setting, $graphic);
            $target = CatalogueReviewContent::unchanged($actor, $review);
            $context = $graphic ? [] : [
                'question' => $review->source_snapshot, 'checks' => $review->requested_checks,
                'reference_text' => $review->reference_text, 'images' => CatalogueReviewContent::images($target),
            ];
            $this->reviews->allowCall($actor, $setting, $review->id, $graphic);
            abort_if($review->{$prefix.'attempts'} >= 3, 409);
            $review->{$prefix.'attempts'}++;
            $review->{$prefix.'status'} = 'running';
            if ($graphic) {
                $review->graphic_started_at = now();
            } else {
                $review->started_at ??= now();
                $review->call_started_at = now();
            }
            $review->{$prefix.'next_attempt_at'} = null;
            $review->{$prefix.'error_code'} = null;
            $review->{$prefix.'error_message'} = null;
            $review->save();
            $call = new CatalogueReviewCall;
            $call->review_request_id = $review->id;
            $call->user_id = $actor->id;
            $call->provider_id = $review->provider_id;
            $call->kind = $graphic ? 'graphic' : 'review';
            $call->attempt = $review->{$prefix.'attempts'};
            $call->model = $snapshot['model'];
            $call->status = 'started';
            $call->started_at = now();
            $call->save();
            $settings = ['api_key' => $setting->api_key, 'model' => $snapshot['model'],
                'max_output_tokens' => $snapshot['max_output_tokens'], 'web_search_enabled' => $snapshot['web_search_enabled'],
                'image_model' => $graphic ? $snapshot['model'] : $setting->image_model];

            return compact('review', 'provider', 'settings', 'call', 'context');
        }, 3);
    }
}
