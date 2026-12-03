<?php

namespace App\Models;

use App\Domain\Events\EventState;
use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\TriviaEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
class TriviaEvent extends Model
{
    /** @use HasFactory<TriviaEventFactory> */
    use HasFactory, HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['state' => EventState::class];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_hosts')->withTimestamps();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(HostInvitation::class);
    }
}
