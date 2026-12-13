<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['kind', 'position', 'path', 'mime', 'size_bytes', 'sha256'])]
#[Hidden(['path', 'sha256'])]
class CatalogueMedia extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'catalogue_media';
}
