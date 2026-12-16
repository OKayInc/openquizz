<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['api_key'])]
#[Fillable(['provider_id'])]
class CatalogueReviewSetting extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted', 'enabled' => 'boolean', 'web_search_enabled' => 'boolean',
            'max_output_tokens' => 'integer', 'daily_request_limit' => 'integer',
            'author_daily_request_limit' => 'integer', 'max_active_requests' => 'integer',
        ];
    }
}
