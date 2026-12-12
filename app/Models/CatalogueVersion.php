<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['snapshot'])]
class CatalogueVersion extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['revision' => 'integer', 'snapshot' => 'array', 'reviewed_at' => 'immutable_datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogueItem::class, 'catalogue_item_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(CatalogueMedia::class)->orderBy('position');
    }
}
