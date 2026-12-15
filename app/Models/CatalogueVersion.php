<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['snapshot', 'submission_key', 'request_hash'])]
class CatalogueVersion extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'revision' => 'integer', 'snapshot' => 'array', 'reviewed_at' => 'immutable_datetime',
            'recommended_correct_points' => 'integer', 'recommended_incorrect_penalty' => 'integer',
            'valid_from' => 'immutable_date', 'valid_until' => 'immutable_date', 'review_on' => 'immutable_date',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogueItem::class, 'catalogue_item_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(CatalogueMedia::class)->orderBy('position');
    }

    public function translationOf(): BelongsTo
    {
        return $this->belongsTo(CatalogueItem::class, 'translation_of_id');
    }
}
