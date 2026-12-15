<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['input', 'provider_snapshot', 'saved_response', 'request_hash', 'submission_key', 'api_token_id'])]
class CatalogueGeneration extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['input' => 'array', 'provider_snapshot' => 'array', 'saved_response' => 'encrypted:array', 'usage' => 'array',
            'amount' => 'integer', 'attempts' => 'integer', 'call_started_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'scheduled_for' => 'immutable_datetime'];
    }
}
