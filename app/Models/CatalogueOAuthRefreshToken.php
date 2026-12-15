<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['secret_hash'])]
class CatalogueOAuthRefreshToken extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'catalogue_oauth_refresh_tokens';

    protected function casts(): array
    {
        return ['scopes' => 'array', 'expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];
    }
}
