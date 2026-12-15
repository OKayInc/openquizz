<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\Providers\GenerationFailure;
use App\Domain\Questions\Providers\GenerationResult;
use App\Jobs\ProcessCatalogueGeneration;
use App\Models\CatalogueAiSetting;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationCall;
use App\Models\CatalogueGenerationSchedule;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueProviderSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Paid work is recorded before dispatch; accepted responses are saved before staging. */
final class CatalogueGenerations
{
    public const ACTIVE = ['queued', 'running', 'waiting', 'staging'];

    public function __construct(private CatalogueAiSettings $settings, private CatalogueImports $imports, private CatalogueApiTokens $tokens) {}

    public function query(User $actor): Builder
    {
        $this->actor($actor);

        return CatalogueGeneration::query()->where('user_id', $actor->id);
    }

    public function find(User $actor, string $id): CatalogueGeneration
    {
        return $this->query($actor)->findOrFail($id);
    }

    public function start(User $actor, array $input, ?CatalogueApiToken $token = null, ?CatalogueGenerationSchedule $schedule = null): CatalogueGeneration
    {
        if (array_diff(array_keys($input), [...GenerationBrief::FIELDS, 'provider_id', 'submission_key']) !== []) {
            throw ValidationException::withMessages(['generation' => 'Use only the documented generation fields.']);
        }
        $data = Validator::make($input, ['provider_id' => ['required', 'string', 'max:50'], 'submission_key' => ['required', 'uuid']])->validate();
        $brief = GenerationBrief::validate(array_intersect_key($input, array_flip(GenerationBrief::FIELDS)));
        $hash = self::requestHash([$data['provider_id'], $brief]);

        return DB::transaction(function () use ($actor, $token, $schedule, $input, $data, $brief, $hash): CatalogueGeneration {
            $actor = $this->actor($actor, true);
            $token = $this->credential($actor, $token, 'generation:write', $schedule !== null);
            if ($schedule !== null) {
                abort_unless($schedule->user_id === $actor->id, 404);
                abort_if($schedule->origin === 'api' && $token === null, 403);
            }
            $key = strtolower($data['submission_key']);
            $existing = CatalogueGeneration::query()->where('user_id', $actor->id)->where('submission_key', $key)->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This Idempotency-Key was already used for a different generation request.');
                $this->redispatchIfStale($existing);

                return $existing;
            }
            [, $configuration, $setting] = $this->settings->ready($data['provider_id'], true);
            if (! array_key_exists('amount', $input)) {
                $brief['amount'] = min($brief['amount'], $configuration->config['max_batch_size']);
            }
            if (! array_key_exists('max_output_tokens', $input)) {
                $brief['max_output_tokens'] = min($brief['max_output_tokens'], $setting->max_output_tokens);
            }
            $brief = GenerationBrief::validate($brief, $configuration->config['max_batch_size'], $setting->max_output_tokens);
            if (CatalogueGeneration::query()->where('user_id', $actor->id)->where('provider_id', $data['provider_id'])
                ->whereIn('status', self::ACTIVE)->count() >= $setting->max_active_requests) {
                throw ValidationException::withMessages(['generation' => 'Finish or cancel an active generation before starting another.']);
            }
            $this->allowCall($actor, $setting);
            $generation = new CatalogueGeneration;
            $generation->user_id = $actor->id;
            $generation->api_token_id = $token?->id;
            $generation->origin = $schedule !== null ? ($schedule->origin === 'api' ? 'schedule_api' : 'schedule') : ($token === null ? 'web' : 'api');
            $generation->schedule_id = $schedule?->id;
            $generation->scheduled_for = $schedule?->next_run_at;
            $generation->provider_id = $data['provider_id'];
            $generation->model = $setting->model;
            $generation->input = $brief;
            $generation->provider_snapshot = ['model' => $setting->model, 'max_output_tokens' => $brief['max_output_tokens']];
            $generation->amount = $brief['amount'];
            $generation->status = 'queued';
            $generation->submission_key = $key;
            $generation->request_hash = $hash;
            $generation->save();
            ProcessCatalogueGeneration::dispatch($generation->id)->afterCommit();
            AuditLog::record('catalogue.generation.queued', $actor);

            return $generation;
        }, 3);
    }

    public function submitExternal(User $actor, array $questions, string $submissionKey, ?CatalogueApiToken $token = null): CatalogueImportBatch
    {
        Validator::make(['questions' => $questions, 'submission_key' => $submissionKey], [
            'questions' => ['required', 'array', 'list', 'min:1', 'max:1000'], 'questions.*' => ['required', 'array'],
            'submission_key' => ['required', 'uuid'],
        ])->validate();
        $encoded = json_encode($questions, JSON_INVALID_UTF8_SUBSTITUTE);
        if (! is_string($encoded) || strlen($encoded) > 2 * 1024 * 1024) {
            throw ValidationException::withMessages(['questions' => 'Keep the submitted question batch within 2 MiB.']);
        }

        return DB::transaction(function () use ($actor, $questions, $submissionKey, $token): CatalogueImportBatch {
            $actor = $this->actor($actor, true);
            $this->credential($actor, $token, 'imports:write');

            return $this->imports->stageGenerated($actor, 'external_ai', $questions, strtolower($submissionKey));
        }, 3);
    }

    public function resume(User $actor, CatalogueGeneration $generation, ?CatalogueApiToken $token = null): CatalogueGeneration
    {
        return DB::transaction(function () use ($actor, $generation, $token): CatalogueGeneration {
            $actor = $this->actor($actor, true);
            $token = $this->credential($actor, $token, 'generation:write');
            $source = CatalogueGeneration::query()->where('user_id', $actor->id)->findOrFail($generation->id);
            CatalogueProviderSetting::query()->where('provider_id', $source->provider_id)->lockForUpdate()->firstOrFail();
            $generation = CatalogueGeneration::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($generation->id);
            if (in_array($generation->status, self::ACTIVE, true)) {
                if (self::deliveryCanResume($generation)) {
                    $generation->origin = $token === null ? 'web' : 'api';
                    $generation->api_token_id = $token?->id;
                    $this->redispatchIfStale($generation);
                }

                return $generation;
            }
            if ($generation->status === 'complete') {
                return $generation;
            }
            abort_unless($generation->status === 'paused', 409,
                'Only paused work can resume. An unknown provider outcome requires a new, explicitly submitted generation request.');
            if ($generation->saved_response === null) {
                [, $configuration, $setting] = $this->settings->ready($generation->provider_id, true);
                GenerationBrief::validate($generation->input, $configuration->config['max_batch_size'], $setting->max_output_tokens);
                abort_unless($setting->model === $generation->provider_snapshot['model'], 409, 'Restore the original model or submit a new generation request.');
                if (CatalogueGeneration::query()->where('user_id', $actor->id)->where('provider_id', $generation->provider_id)
                    ->whereIn('status', self::ACTIVE)->count() >= $setting->max_active_requests) {
                    throw ValidationException::withMessages(['generation' => 'Finish or cancel an active generation before resuming another.']);
                }
                $this->allowCall($actor, $setting, $generation->id);
            }
            $generation->origin = $token === null ? 'web' : 'api';
            $generation->api_token_id = $token?->id;
            $generation->status = 'queued';
            $generation->error_code = null;
            $generation->error_message = null;
            $generation->next_attempt_at = null;
            $generation->save();
            ProcessCatalogueGeneration::dispatch($generation->id)->afterCommit();
            AuditLog::record('catalogue.generation.resumed', $actor);

            return $generation;
        }, 3);
    }

    public function cancel(User $actor, CatalogueGeneration $generation, ?CatalogueApiToken $token = null): CatalogueGeneration
    {
        return DB::transaction(function () use ($actor, $generation, $token): CatalogueGeneration {
            $actor = $this->actor($actor, true);
            $this->credential($actor, $token, 'generation:write');
            $generation = CatalogueGeneration::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($generation->id);
            if ($generation->status === 'cancelled') {
                return $generation;
            }
            abort_unless(in_array($generation->status, ['queued', 'waiting', 'paused'], true), 409,
                'Only queued, waiting or paused work can be cancelled. A provider call already in progress may incur usage.');
            $generation->status = 'cancelled';
            $generation->completed_at = now();
            $generation->next_attempt_at = null;
            $generation->save();
            AuditLog::record('catalogue.generation.cancelled', $actor);

            return $generation;
        }, 3);
    }

    public function process(string $id): ?int
    {
        $lock = Cache::lock('catalogue-generation:'.$id, 90);
        if (! $lock->get()) {
            return 5;
        }
        try {
            $work = $this->prepare($id);
            if ($work === null) {
                return null;
            }
            if (isset($work['delay'])) {
                return $work['delay'];
            }
            if (isset($work['call'])) {
                try {
                    $result = $work['provider']->generate($work['generation']->input, [
                        'api_key' => $work['setting']->api_key, 'model' => $work['generation']->provider_snapshot['model'],
                        'max_output_tokens' => $work['generation']->input['max_output_tokens'],
                    ], $work['call']->id);
                } catch (GenerationFailure $error) {
                    return $this->providerFailed($work['generation']->id, $work['call']->id, $error);
                } catch (Throwable) {
                    $this->interrupted($id);

                    return null;
                }
                $this->saveResponse($id, $work['call']->id, $result);
            }
            $this->stage($id);
        } catch (Throwable) {
            // Never report provider exception text, supplied references or credentials.
            $this->interrupted($id);
        } finally {
            $lock->release();
        }

        return null;
    }

    public static function deliveryCanResume(CatalogueGeneration $generation): bool
    {
        return in_array($generation->status, self::ACTIVE, true)
            && $generation->updated_at?->lessThanOrEqualTo(now()->subMinutes(2))
            && ! $generation->next_attempt_at?->isFuture();
    }

    /** Internal recovery after account authorization; processing rechecks authority before any call. */
    public function redispatchIfStale(CatalogueGeneration $generation): bool
    {
        if (! self::deliveryCanResume($generation)) {
            return false;
        }
        // A failed after-commit enqueue can be retried without creating another generation.
        // The existing worker lease and durable call marker still guard all billable work.
        $generation->touch();
        ProcessCatalogueGeneration::dispatch($generation->id)->afterCommit();

        return true;
    }

    private function prepare(string $id): ?array
    {
        $source = CatalogueGeneration::find($id);
        if ($source === null || ! in_array($source->status, self::ACTIVE, true)) {
            return null;
        }

        return DB::transaction(function () use ($source): ?array {
            $actor = $this->actor(User::findOrFail($source->user_id), true);
            // Admission and worker starts serialize on the provider before locking reservations.
            // A locking read also avoids an older MariaDB REPEATABLE READ snapshot for quotas.
            CatalogueProviderSetting::query()->where('provider_id', $source->provider_id)->lockForUpdate()->firstOrFail();
            $generation = CatalogueGeneration::query()->lockForUpdate()->findOrFail($source->id);
            if (! in_array($generation->status, self::ACTIVE, true)) {
                return null;
            }
            $this->originCredential($actor, $generation);
            if ($generation->saved_response !== null) {
                return ['generation' => $generation];
            }
            if ($generation->status === 'running' && $generation->call_started_at !== null) {
                $this->markUnknown($generation);

                return null;
            }
            if ($generation->next_attempt_at?->isFuture()) {
                return ['delay' => max(1, (int) now()->diffInSeconds($generation->next_attempt_at))];
            }
            [$provider, $configuration, $setting] = $this->settings->ready($generation->provider_id, true);
            abort_unless($setting->model === $generation->provider_snapshot['model'], 409);
            GenerationBrief::validate($generation->input, $configuration->config['max_batch_size'], $setting->max_output_tokens);
            $this->allowCall($actor, $setting, $generation->id);
            abort_if($generation->attempts >= 3, 409);
            $generation->attempts++;
            $generation->status = 'running';
            $generation->started_at ??= now();
            $generation->call_started_at = now();
            $generation->next_attempt_at = null;
            $generation->error_code = null;
            $generation->error_message = null;
            $generation->save();
            $call = new CatalogueGenerationCall;
            $call->generation_id = $generation->id;
            $call->user_id = $actor->id;
            $call->provider_id = $generation->provider_id;
            $call->attempt = $generation->attempts;
            $call->status = 'started';
            $call->started_at = now();
            $call->save();

            return compact('generation', 'provider', 'setting', 'call');
        }, 3);
    }

    private function saveResponse(string $id, string $callId, GenerationResult $result): void
    {
        DB::transaction(function () use ($id, $callId, $result): void {
            $generation = CatalogueGeneration::query()->lockForUpdate()->findOrFail($id);
            $generation->saved_response = ['rows' => $result->rows, 'model' => $result->model,
                'response_id' => $result->responseId, 'usage' => $result->usage];
            $generation->model = $result->model;
            $generation->usage = $result->usage;
            $generation->status = 'staging';
            $generation->save();
            CatalogueGenerationCall::query()->whereKey($callId)->update([
                'status' => 'succeeded', 'usage' => json_encode($result->usage), 'finished_at' => now(),
            ]);
        }, 3);
    }

    private function stage(string $id): void
    {
        $source = CatalogueGeneration::findOrFail($id);
        DB::transaction(function () use ($source): void {
            $actor = $this->actor(User::findOrFail($source->user_id), true);
            $generation = CatalogueGeneration::query()->lockForUpdate()->findOrFail($source->id);
            if ($generation->status === 'complete') {
                return;
            }
            $this->originCredential($actor, $generation);
            abort_unless(in_array($generation->status, self::ACTIVE, true) && $generation->saved_response !== null, 409);
            $response = $generation->saved_response;
            $batch = $this->imports->stageGenerated($actor, $generation->provider_id, $response['rows'], $generation->id, [
                'generation_id' => $generation->id, 'model' => $response['model'],
                'provider_response_id' => $response['response_id'], 'usage' => $response['usage'],
            ]);
            $generation->import_batch_id = $batch->id;
            $generation->status = 'complete';
            $generation->completed_at = now();
            $generation->error_code = null;
            $generation->error_message = null;
            $generation->save();
        }, 3);
    }

    private function providerFailed(string $id, string $callId, GenerationFailure $error): ?int
    {
        return DB::transaction(function () use ($id, $callId, $error): ?int {
            $generation = CatalogueGeneration::query()->lockForUpdate()->findOrFail($id);
            $delay = $error->retryAfter !== null && ! $error->outcomeUnknown && $generation->attempts < 3
                ? max(1, min(300, $error->retryAfter)) : null;
            $generation->status = $error->outcomeUnknown ? 'outcome_unknown' : ($delay === null ? 'failed' : 'waiting');
            $generation->error_code = $error->errorCode;
            $generation->error_message = mb_substr($error->getMessage(), 0, 500);
            $generation->usage = $error->usage === [] ? null : $error->usage;
            $generation->next_attempt_at = $delay === null ? null : now()->addSeconds($delay);
            $generation->completed_at = $delay === null ? now() : null;
            $generation->save();
            CatalogueGenerationCall::query()->whereKey($callId)->update([
                'status' => $error->outcomeUnknown ? 'outcome_unknown' : 'failed',
                'error_code' => $error->errorCode, 'finished_at' => now(),
                'usage' => $error->usage === [] ? null : json_encode($error->usage),
            ]);

            return $delay;
        }, 3);
    }

    public function interrupted(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $generation = CatalogueGeneration::query()->lockForUpdate()->find($id);
            if ($generation === null || ! in_array($generation->status, self::ACTIVE, true)) {
                return;
            }
            if ($generation->status === 'running' && $generation->call_started_at !== null && $generation->saved_response === null) {
                $this->markUnknown($generation);

                return;
            }
            $generation->status = 'paused';
            $generation->error_code = 'processing_paused';
            $generation->error_message = $generation->saved_response !== null
                ? 'A provider response is saved. Restore author access and provider availability, then resume staging without another AI call.'
                : 'Generation paused before a provider call. Check account access, provider settings and daily allowances before resuming.';
            $generation->next_attempt_at = null;
            $generation->save();
        }, 3);
    }

    private function markUnknown(CatalogueGeneration $generation): void
    {
        $generation->status = 'outcome_unknown';
        $generation->error_code = 'outcome_unknown';
        $generation->error_message = 'The provider may have received this request. It will not be sent again automatically. Check provider usage before explicitly submitting a new generation.';
        $generation->next_attempt_at = null;
        $generation->completed_at = now();
        $generation->save();
        CatalogueGenerationCall::query()->where('generation_id', $generation->id)->where('status', 'started')
            ->update(['status' => 'outcome_unknown', 'error_code' => 'outcome_unknown', 'finished_at' => now()]);
    }

    private function allowCall(User $actor, CatalogueAiSetting $setting, ?string $currentId = null): void
    {
        $calls = CatalogueGenerationCall::query()->where('provider_id', $setting->provider_id)->where('started_at', '>=', now()->subDay());
        $reserved = CatalogueGeneration::query()->where('provider_id', $setting->provider_id)->whereIn('status', self::ACTIVE)->where('attempts', 0);
        if ($currentId !== null) {
            $reserved->whereKeyNot($currentId);
        }
        $currentCalls = $calls->lockForUpdate()->get(['id', 'user_id']);
        $currentReservations = $reserved->lockForUpdate()->get(['id', 'user_id']);
        if ($currentCalls->count() + $currentReservations->count() >= $setting->daily_request_limit) {
            throw ValidationException::withMessages(['generation' => 'The provider’s call allowance for the past 24 hours is reserved or used. Try again after an earlier call leaves that window.']);
        }
        if ($currentCalls->where('user_id', $actor->id)->count() + $currentReservations->where('user_id', $actor->id)->count() >= $setting->author_daily_request_limit) {
            throw ValidationException::withMessages(['generation' => 'Your provider-call allowance for the past 24 hours is reserved or used.']);
        }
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

    public function credential(User $actor, ?CatalogueApiToken $token, string $scope, bool $continued = false): ?CatalogueApiToken
    {
        if ($token === null) {
            return null;
        }
        $token = CatalogueApiToken::query()->where('user_id', $actor->id)->findOrFail($token->id);
        abort_unless($continued ? $this->tokens->permitsContinuedWork($token, $scope)
            : $this->tokens->permitsWork($token, $scope), 403);

        return $token;
    }

    private function originCredential(User $actor, CatalogueGeneration $generation): void
    {
        $token = $generation->api_token_id === null ? null : CatalogueApiToken::find($generation->api_token_id);
        abort_if(in_array($generation->origin, ['api', 'schedule_api'], true) && $token === null, 403);
        $this->credential($actor, $token, 'generation:write', $generation->origin === 'schedule_api');
    }

    public static function requestHash(array $value): string
    {
        $canonical = function (array $data) use (&$canonical): array {
            if (! array_is_list($data)) {
                ksort($data);
            }

            return array_map(fn ($item) => is_array($item) ? $canonical($item) : $item, $data);
        };

        return hash('sha256', json_encode($canonical($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
