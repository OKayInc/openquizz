<?php

namespace App\Http\Resources;

use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationSchedule;

/** Integration receipts expose progress; private briefs require a separate read scope. */
final class CatalogueGenerationResources
{
    /** Lists never load the potentially large encrypted provider response. */
    public const LIST_COLUMNS = [
        'id', 'provider_id', 'model', 'status', 'amount', 'attempts', 'usage', 'import_batch_id',
        'input', 'provider_snapshot', 'error_code', 'error_message', 'next_attempt_at',
        'started_at', 'completed_at', 'created_at', 'updated_at',
    ];

    public const STATUSES = [
        'queued' => 'Queued', 'running' => 'Generating', 'waiting' => 'Waiting to retry',
        'staging' => 'Saving for review', 'complete' => 'Ready for review',
        'paused' => 'Paused', 'failed' => 'Stopped with an error',
        'outcome_unknown' => 'Result unknown', 'cancelled' => 'Cancelled',
    ];

    public static function receipt(CatalogueGeneration $generation): array
    {
        $usage = [];
        foreach (['input_tokens', 'output_tokens', 'total_tokens'] as $field) {
            if (isset($generation->usage[$field])) {
                $usage[$field] = (int) $generation->usage[$field];
            }
        }
        $data = [
            'id' => $generation->id, 'provider_id' => $generation->provider_id,
            'model' => $generation->model, 'status' => $generation->status,
            'amount' => (int) $generation->amount,
            'max_output_tokens' => (int) ($generation->input['max_output_tokens'] ?? $generation->provider_snapshot['max_output_tokens'] ?? 0),
            'attempts' => (int) $generation->attempts, 'usage' => $usage === [] ? null : $usage,
            'import_batch_id' => $generation->import_batch_id,
            'error' => $generation->error_code === null ? null : [
                'code' => $generation->error_code, 'message' => $generation->error_message,
            ],
            'links' => ['self' => route('api.v1.generations.show', $generation->id)],
        ];
        if ($generation->import_batch_id !== null) {
            $data['links']['import_batch'] = route('api.v1.imports.show', $generation->import_batch_id);
        }
        foreach (['next_attempt_at', 'started_at', 'completed_at', 'created_at', 'updated_at'] as $field) {
            $data[$field] = $generation->{$field}?->toIso8601String();
        }

        return $data;
    }

    public static function detail(CatalogueGeneration $generation): array
    {
        return [...self::receipt($generation), 'input' => $generation->input];
    }

    public static function scheduleReceipt(CatalogueGenerationSchedule $schedule): array
    {
        $data = [
            'id' => $schedule->id, 'name' => $schedule->name, 'provider_id' => $schedule->provider_id,
            'active' => (bool) $schedule->active, 'interval_hours' => (int) $schedule->interval_hours,
            'last_generation_id' => $schedule->last_generation_id, 'error' => $schedule->error_message,
            'links' => ['self' => route('api.v1.generation-schedules.show', $schedule->id)],
        ];
        foreach (['next_run_at', 'created_at', 'updated_at'] as $field) {
            $data[$field] = $schedule->{$field}?->toIso8601String();
        }

        return $data;
    }

    public static function scheduleDetail(CatalogueGenerationSchedule $schedule): array
    {
        return [...self::scheduleReceipt($schedule), 'brief' => $schedule->brief];
    }
}
