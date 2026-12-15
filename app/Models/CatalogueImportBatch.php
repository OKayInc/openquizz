<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['provider_state', 'pending_page', 'submission_key', 'request_hash'])]
class CatalogueImportBatch extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'query' => 'array', 'provider_state' => 'encrypted:array',
            'pending_page' => 'encrypted:array', 'consecutive_failures' => 'integer',
            'requires_enrichment' => 'boolean', 'requested_count' => 'integer',
            'processed_count' => 'integer', 'valid_count' => 'integer', 'invalid_count' => 'integer',
            'duplicate_count' => 'integer', 'imported_count' => 'integer', 'rejected_count' => 'integer',
            'started_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CatalogueImportItem::class, 'batch_id')->orderBy('position');
    }
}
