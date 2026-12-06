<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

class ParticipantInvitation extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TriviaEvent::class, 'trivia_event_id');
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }

    public function reviewUrl(): string
    {
        return URL::temporarySignedRoute('participant-invitations.show', $this->expires_at, ['invitation' => $this->id]);
    }
}
