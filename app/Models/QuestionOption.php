<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['label', 'is_correct', 'position', 'image_path', 'image_mime', 'image_size_bytes', 'image_sha256'])]
#[Hidden(['is_correct', 'image_path', 'image_sha256'])]
class QuestionOption extends Model
{
    use HasUuidPrimaryKey;

    protected function casts(): array
    {
        return ['is_correct' => 'boolean', 'position' => 'integer', 'image_size_bytes' => 'integer'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(TriviaQuestion::class, 'trivia_question_id');
    }
}
