<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['path', 'mime', 'size_bytes', 'sha256', 'position'])]
#[Hidden(['path', 'sha256'])]
class QuestionImage extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['position' => 'integer', 'size_bytes' => 'integer'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(TriviaQuestion::class, 'trivia_question_id');
    }
}
