<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['secret_hash', 'code_challenge'])]
class CatalogueOAuthCode extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'catalogue_oauth_codes';

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];
    }
}
