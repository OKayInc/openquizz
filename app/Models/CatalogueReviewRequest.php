<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden([
    'api_token_id', 'execution_token_id', 'graphic_token_id', 'submission_key', 'request_hash', 'pending_key',
    'source_fingerprint', 'reference_text', 'source_snapshot', 'saved_response', 'result', 'validation_errors',
    'acceptance_key', 'acceptance_hash', 'resolution_notes', 'graphic_submission_key', 'graphic_request_hash',
    'graphic_prompt', 'graphic_saved_response', 'graphic_path', 'graphic_sha256',
])]
class CatalogueReviewRequest extends Model
{
    use HasUuidPrimaryKey;

    protected $attributes = [
        'provider_id' => 'openai', 'origin' => 'web', 'status' => 'awaiting_provider', 'attempts' => 0,
        'graphic_status' => 'none', 'graphic_origin' => 'web', 'graphic_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'requested_checks' => 'array', 'reference_text' => 'encrypted', 'source_snapshot' => 'encrypted:array',
            'provider_snapshot' => 'array', 'saved_response' => 'encrypted:array', 'result' => 'encrypted:array',
            'validation_errors' => 'array', 'usage' => 'array', 'attempts' => 'integer',
            'started_at' => 'immutable_datetime', 'call_started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'next_attempt_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime', 'resolution_notes' => 'encrypted',
            'graphic_prompt' => 'encrypted', 'graphic_provider_snapshot' => 'array',
            'graphic_saved_response' => 'encrypted:array', 'graphic_attempts' => 'integer',
            'graphic_usage' => 'array', 'graphic_started_at' => 'immutable_datetime',
            'graphic_completed_at' => 'immutable_datetime', 'graphic_next_attempt_at' => 'immutable_datetime',
            'graphic_size_bytes' => 'integer',
        ];
    }
}
