<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class CatalogueOAuthGrant extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'catalogue_oauth_grants';

    protected function casts(): array
    {
        return ['scopes' => 'array', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(CatalogueOAuthClient::class, 'client_id');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at?->isFuture()
            && $this->client()->whereNull('revoked_at')->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())->first(['id']) !== null;
    }

    public function permits(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }
}
