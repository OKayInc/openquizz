<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['api_token_id', 'submission_key', 'request_hash', 'pending_key', 'source_fingerprint'])]
class CatalogueReviewRequest extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['requested_checks' => 'array'];
    }
}
