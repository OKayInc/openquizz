<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogueItem extends Model
{
    use HasUuidPrimaryKey;

    public function versions(): HasMany
    {
        return $this->hasMany(CatalogueVersion::class);
    }
}
