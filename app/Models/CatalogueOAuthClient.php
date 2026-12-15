<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['secret_hash', 'submission_id'])]
class CatalogueOAuthClient extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'catalogue_oauth_clients';

    protected function casts(): array
    {
        return ['redirect_uris' => 'array', 'scopes' => 'array', 'revoked_at' => 'immutable_datetime'];
    }
}
