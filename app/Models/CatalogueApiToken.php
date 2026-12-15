<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Hidden(['token_hash', 'submission_id'])]
class CatalogueApiToken extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'requests_per_minute' => 'integer',
            'expires_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function permits(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at?->isFuture()
            && ($this->oauth_grant_id === null || CatalogueOAuthGrant::query()->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())
                ->find($this->oauth_grant_id)?->isActive() === true);
    }
}
