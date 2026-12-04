<?php

namespace App\Models;

use App\Domain\Questions\AnswerType;
use App\Domain\Scoring\ScoreRules;
use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['question_category_id', 'prompt', 'answer_type', 'exact_answer', 'correct_points', 'incorrect_penalty', 'time_limit_seconds'])]
#[Hidden(['exact_answer'])]
class TriviaQuestion extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return [
            'answer_type' => AnswerType::class,
            'position' => 'integer',
            'correct_points' => 'integer',
            'incorrect_penalty' => 'integer',
            'time_limit_seconds' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TriviaEvent::class, 'trivia_event_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(QuestionCategory::class, 'question_category_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(QuestionImage::class)->orderBy('position');
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('position');
    }

    public function scoreRules(): ScoreRules
    {
        return $this->correct_points === null
            ? $this->event->scoreRules()
            : new ScoreRules($this->correct_points, $this->incorrect_penalty);
    }

    public function timeLimitSeconds(): int
    {
        return $this->time_limit_seconds ?? $this->event->question_time_limit_seconds;
    }
}
