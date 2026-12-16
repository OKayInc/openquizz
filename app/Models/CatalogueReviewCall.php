<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;

class CatalogueReviewCall extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['attempt' => 'integer', 'usage' => 'array', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
