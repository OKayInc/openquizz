<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'name_key'])]
#[Hidden(['name_key'])]
class QuestionCategory extends Model
{
    use HasUuidPrimaryKey;

    public function event(): BelongsTo
    {
        return $this->belongsTo(TriviaEvent::class, 'trivia_event_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(TriviaQuestion::class);
    }
}
