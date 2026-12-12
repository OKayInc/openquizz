<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScoreEntry extends Model
{
    use HasUuidPrimaryKey;

    public const UPDATED_AT = null;

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PlayAttempt::class, 'play_attempt_id');
    }
}
