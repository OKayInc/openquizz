<?php

namespace App\Models;

use App\Domain\Gameplay\QuestionState;
use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiveRound extends Model
{
    use HasUuidPrimaryKey;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function attempts(): HasMany
    {
        return $this->hasMany(PlayAttempt::class);
    }

    public function buzzer(): bool
    {
        return ($this->question_snapshot['answer_mode'] ?? $this->event->answer_mode->value) === 'buzzer';
    }

    public function phone(): bool
    {
        return $this->buzzer() && ($this->question_snapshot['buzzer_delivery'] ?? 'verbal') === 'phone';
    }

    protected function casts(): array
    {
        return [
            'state' => QuestionState::class,
            'question_snapshot' => 'array',
            'answer_snapshot' => 'array',
            'eligible_ids' => 'array', 'is_tiebreaker' => 'boolean', 'remaining_us' => 'integer',
            'duration_seconds' => 'integer',
            'remaining_seconds' => 'integer',
            'opened_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'answer_deadline_at' => 'immutable_datetime',
            'contestant_count' => 'integer',
            'closed_at' => 'immutable_datetime',
            'revealed_at' => 'immutable_datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TriviaEvent::class, 'trivia_event_id');
    }
}
