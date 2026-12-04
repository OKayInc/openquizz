<?php

namespace App\Domain\Questions;

use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;

/** Explicit allowlist: never serialize a full question or option model. */
final class AudienceQuestion
{
    public static function preview(TriviaEvent $event, TriviaQuestion $question): array
    {
        return [
            'prompt' => $question->prompt,
            'answer_type' => $question->answer_type->value,
            'time_limit_seconds' => $question->time_limit_seconds ?? $event->question_time_limit_seconds,
            'images' => $question->images->map(fn ($image): array => [
                'url' => route('events.questions.images.show', [$event, $question, $image]),
            ])->all(),
            'options' => $question->answer_type === AnswerType::MultipleChoice
                ? $question->options->map(fn ($option): array => [
                    'label' => $option->label,
                    'image_url' => $option->image_path === null
                        ? null
                        : route('events.questions.options.image', [$event, $question, $option]),
                ])->all()
                : [],
        ];
    }
}
