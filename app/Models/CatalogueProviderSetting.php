<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider_id', 'enabled', 'config'])]
class CatalogueProviderSetting extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'config' => 'array'];
    }
}
