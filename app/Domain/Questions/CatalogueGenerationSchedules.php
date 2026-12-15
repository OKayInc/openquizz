<?php

namespace App\Domain\Questions;

use App\Domain\Identity\AuditLog;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationSchedule;
use App\Models\User;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Fixed-interval scheduling coalesces missed ticks and never performs provider HTTP. */
final class CatalogueGenerationSchedules
{
    public function __construct(private CatalogueGenerations $generations, private CatalogueAiSettings $settings) {}

    public function query(User $actor): Builder
    {
        $this->generations->actor($actor);

        return CatalogueGenerationSchedule::query()->where('user_id', $actor->id);
    }

    public function find(User $actor, string $id): CatalogueGenerationSchedule
    {
        return $this->query($actor)->findOrFail($id);
    }

    public function save(User $actor, ?CatalogueGenerationSchedule $schedule, array $input, ?CatalogueApiToken $token = null): CatalogueGenerationSchedule
    {
        $fields = $schedule === null ? ['name', 'provider_id', 'interval_hours', 'active', 'brief', 'submission_key'] : ['name', 'interval_hours', 'active'];
        if (array_diff(array_keys($input), $fields) !== []) {
            throw ValidationException::withMessages(['schedule' => 'Use only documented schedule fields. Create a new schedule to change its provider or brief.']);
        }
        $rules = ['name' => [$schedule === null ? 'required' : 'sometimes', 'string', 'max:100'],
            'interval_hours' => [$schedule === null ? 'required' : 'sometimes', 'integer', 'min:1', 'max:168'],
            'active' => ['sometimes', 'boolean']];
        if ($schedule === null) {
            $rules += ['provider_id' => ['required', 'string', 'max:50'], 'brief' => ['required', 'array'], 'submission_key' => ['required', 'uuid']];
            $input += ['active' => false];
        }
        $data = Validator::make($input, $rules)->validate();
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            if ($data['name'] === '') {
                throw ValidationException::withMessages(['name' => 'Enter a name for the schedule.']);
            }
        }
        if ($schedule === null) {
            $data['brief'] = GenerationBrief::validate($data['brief']);
        }
        $hash = $schedule === null ? CatalogueGenerations::requestHash([
            $data['provider_id'], $data['name'], (int) $data['interval_hours'], (bool) $data['active'], $data['brief'],
        ]) : null;

        return DB::transaction(function () use ($actor, $schedule, $token, $input, $data, $hash): CatalogueGenerationSchedule {
            $actor = $this->generations->actor($actor, true);
            $token = $this->generations->credential($actor, $token, 'generation:write');
            $creating = $schedule === null;
            if ($creating) {
                $key = strtolower($data['submission_key']);
                $existing = CatalogueGenerationSchedule::query()->where('user_id', $actor->id)->where('submission_key', $key)->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This Idempotency-Key was already used for a different schedule.');

                    return $existing;
                }
                if (CatalogueGenerationSchedule::query()->where('user_id', $actor->id)->count() >= 50) {
                    throw ValidationException::withMessages(['schedule' => 'An account can keep up to 50 generation schedules. Reuse an existing schedule.']);
                }
                $schedule = new CatalogueGenerationSchedule;
                $schedule->user_id = $actor->id;
                $schedule->provider_id = $data['provider_id'];
                $schedule->brief = $data['brief'];
                $schedule->submission_key = $key;
                $schedule->request_hash = $hash;
            } else {
                $schedule = CatalogueGenerationSchedule::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($schedule->id);
            }
            $active = (bool) ($data['active'] ?? $schedule->active ?? false);
            $interval = (int) ($data['interval_hours'] ?? $schedule->interval_hours);
            if ($active && (! $schedule->active || $creating)
                && CatalogueGenerationSchedule::query()->where('user_id', $actor->id)->where('active', true)->count() >= 10) {
                throw ValidationException::withMessages(['active' => 'Pause another schedule before enabling more than 10 at once.']);
            }
            if ($creating || $active) {
                [, $configuration, $setting] = $this->settings->ready($schedule->provider_id, true);
                $brief = $schedule->brief;
                if ($creating && ! array_key_exists('amount', $input['brief'])) {
                    $brief['amount'] = min($brief['amount'], $configuration->config['max_batch_size']);
                }
                if ($creating && ! array_key_exists('max_output_tokens', $input['brief'])) {
                    $brief['max_output_tokens'] = min($brief['max_output_tokens'], $setting->max_output_tokens);
                }
                $schedule->brief = GenerationBrief::validate($brief, $configuration->config['max_batch_size'], $setting->max_output_tokens);
            }
            if (! $creating && $active && ! $schedule->active && $schedule->last_generation_id !== null) {
                $last = CatalogueGeneration::find($schedule->last_generation_id);
                if ($last?->status === 'paused') {
                    throw ValidationException::withMessages(['active' => 'Resume or cancel the previous paused generation before enabling this schedule.']);
                }
                if (in_array($last?->status, ['failed', 'outcome_unknown'], true)) {
                    // Explicit reactivation authorizes a new occurrence, never a retry of the uncertain call.
                    // The previous request remains in history with its original schedule_id.
                    $schedule->last_generation_id = null;
                }
            }
            // A direct edit explicitly reauthorizes recurring work with the current caller.
            $schedule->origin = $token === null ? 'web' : 'api';
            $schedule->api_token_id = $token?->id;
            $schedule->name = $data['name'] ?? $schedule->name;
            if (! $active) {
                $schedule->next_run_at = null;
            } elseif ($creating || ! $schedule->active || $interval !== $schedule->interval_hours || $schedule->next_run_at === null) {
                $schedule->next_run_at = now()->addHours($interval);
            }
            $schedule->interval_hours = $interval;
            $schedule->active = $active;
            $schedule->error_message = null;
            $schedule->save();
            AuditLog::record($creating ? 'catalogue.generation_schedule.created' : 'catalogue.generation_schedule.updated', $actor);

            return $schedule;
        }, 3);
    }

    public function dispatchDue(): int
    {
        $due = CatalogueGenerationSchedule::query()->where('active', true)->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')->orderBy('id')->limit(100)->get(['id', 'user_id']);
        $queued = 0;
        foreach ($due as $source) {
            $queued += DB::transaction(function () use ($source): int {
                // Follow the account -> schedule -> provider lock order used by edits and admission.
                $actor = User::query()->lockForUpdate()->find($source->user_id);
                $schedule = CatalogueGenerationSchedule::query()->lockForUpdate()->find($source->id);
                if ($actor === null || $schedule === null || ! $schedule->active || $schedule->next_run_at === null || $schedule->next_run_at->isFuture()) {
                    return 0;
                }
                try {
                    $this->generations->actor($actor);
                    $token = $schedule->api_token_id === null ? null : CatalogueApiToken::find($schedule->api_token_id);
                    abort_if($schedule->origin === 'api' && $token === null, 403);
                    $this->generations->credential($actor, $token, 'generation:write', true);
                } catch (Throwable $error) {
                    if (app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($error)) {
                        throw $error;
                    }
                    $this->pause($schedule, 'Schedule paused because account or integration access changed. Restore access and explicitly enable it again.');

                    return 0;
                }
                $last = $schedule->last_generation_id === null ? null : CatalogueGeneration::find($schedule->last_generation_id);
                if ($last !== null && in_array($last->status, ['outcome_unknown', 'paused', 'failed'], true)) {
                    $this->pause($schedule, 'Schedule paused because the previous generation needs attention. Check its result and provider usage. Enabling again after a failed or uncertain result authorizes a new billable batch. Resume or cancel paused work first.');

                    return 0;
                }
                if ($last !== null && in_array($last->status, CatalogueGenerations::ACTIVE, true)) {
                    $this->generations->redispatchIfStale($last);
                    $schedule->next_run_at = now()->addHours($schedule->interval_hours);
                    $schedule->error_message = 'The previous generation is still active. No overlapping batch was queued; the next interval will check again.';
                    $schedule->save();

                    return 0;
                }
                try {
                    $generation = $this->generations->start($actor, [
                        ...$schedule->brief, 'provider_id' => $schedule->provider_id, 'submission_key' => (string) Str::uuid7(),
                    ], $token, $schedule);
                } catch (ValidationException $error) {
                    if (array_key_exists('generation', $error->errors())) {
                        $schedule->next_run_at = now()->addHours($schedule->interval_hours);
                        $schedule->error_message = 'No batch was queued because the current provider-call or active-work allowance was reached. The next interval will check again.';
                        $schedule->save();
                    } else {
                        $this->pause($schedule, 'Schedule paused because its provider or generation brief is no longer available under the current settings.');
                    }

                    return 0;
                } catch (Throwable $error) {
                    // A nested transaction cannot recover a snapshot conflict itself.
                    // Let the outer boundary retry before saving any schedule state.
                    if (app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($error)) {
                        throw $error;
                    }
                    $this->pause($schedule, 'Schedule paused before queuing a batch. Check account access and provider settings before enabling it again.');

                    return 0;
                }
                $schedule->last_generation_id = $generation->id;
                $schedule->next_run_at = now()->addHours($schedule->interval_hours);
                $schedule->error_message = null;
                $schedule->save();

                return 1;
            }, 3);
        }

        return $queued;
    }

    private function pause(CatalogueGenerationSchedule $schedule, string $message): void
    {
        $schedule->active = false;
        $schedule->next_run_at = null;
        $schedule->error_message = $message;
        $schedule->save();
    }
}
