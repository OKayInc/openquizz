<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['answer', 'correct', 'awarded'])]
class PlayAttempt extends Model
{
    use HasUuidPrimaryKey;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'correct' => 'boolean', 'awarded' => 'integer', 'sequence' => 'integer',
            'buzz_ms' => 'integer', 'answer_ms' => 'integer', 'speech_remaining_us' => 'integer',
            'submitted_at' => 'immutable_datetime', 'granted_at' => 'immutable_datetime',
            'buzzed_at' => 'immutable_datetime', 'speech_deadline' => 'immutable_datetime',
            'spoken_at' => 'immutable_datetime', 'judged_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(LiveRound::class, 'live_round_id');
    }
}
