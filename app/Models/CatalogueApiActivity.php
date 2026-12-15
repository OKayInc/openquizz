<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogueApiActivity extends Model
{
    use HasUuidPrimaryKey;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['status' => 'integer', 'duration_ms' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(CatalogueApiToken::class, 'token_id');
    }
}
