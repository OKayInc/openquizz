<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['brief', 'api_token_id', 'submission_key', 'request_hash'])]
class CatalogueGenerationSchedule extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['brief' => 'array', 'active' => 'boolean', 'interval_hours' => 'integer', 'next_run_at' => 'immutable_datetime'];
    }
}
