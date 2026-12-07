<?php

namespace App\Models;

use App\Domain\Gameplay\QuestionState;
use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveRound extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'state' => QuestionState::class,
            'question_snapshot' => 'array',
            'answer_snapshot' => 'array',
            'duration_seconds' => 'integer',
            'remaining_seconds' => 'integer',
            'opened_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'revealed_at' => 'immutable_datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TriviaEvent::class, 'trivia_event_id');
    }
}
