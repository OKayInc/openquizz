<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['raw_payload', 'candidate', 'validation_errors', 'enrichment', 'promotion_key', 'canonical_key', 'text_fingerprint'])]
class CatalogueImportItem extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'position' => 'integer', 'requires_enrichment' => 'boolean',
            'raw_payload' => 'array', 'candidate' => 'array', 'validation_errors' => 'array',
            'provenance' => 'array', 'enrichment' => 'array', 'imported_at' => 'immutable_datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CatalogueImportBatch::class, 'batch_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function catalogueVersion(): BelongsTo
    {
        return $this->belongsTo(CatalogueVersion::class);
    }
}
