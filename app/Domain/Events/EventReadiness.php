<?php

namespace App\Domain\Events;

use App\Domain\Billing\AdmissionPrice;
use App\Domain\Billing\RefundPolicy;
use App\Domain\Gameplay\AnswerMode;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Questions\AnswerType;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class EventReadiness
{
    /**
     * Read-only check. Publication repeats it under the event mutation lock.
     *
     * @return array{question_count: int, issues: list<string>}
     */
    public function inspect(TriviaEvent $event, bool $verifyHashes = false): array
    {
        $issues = [];
        if (trim($event->name) === '') {
            $issues[] = 'Enter an event name.';
        }
        if (! $event->hosts()->exists()) {
            $issues[] = 'Assign at least one event host.';
        }
        if (EventVisibility::tryFrom((string) $event->getRawOriginal('visibility')) === null
            || AnswerMode::tryFrom((string) $event->getRawOriginal('answer_mode')) === null
            || ParticipationMode::tryFrom((string) $event->getRawOriginal('participation_mode')) === null) {
            $issues[] = 'Event visibility or gameplay mode is invalid. Save event settings again.';
        }
        if (! $this->validScore($event->correct_points, $event->incorrect_penalty)) {
            $issues[] = 'Event scoring must have a positive reward smaller than the penalty.';
        }
        if (! $this->validTime($event->question_time_limit_seconds)) {
            $issues[] = 'Event time limit must be between 1 and 3600 seconds.';
        }
        if ($event->payment_required && ! AdmissionPrice::valid($event->admission_price_minor, $event->admission_currency)) {
            $issues[] = 'Paid events require a positive admission price and a supported currency.';
        }
        if ($event->payment_required) {
            $policy = RefundPolicy::tryFrom((string) $event->refund_policy);
            if ($policy === null && $event->state === EventState::Draft) {
                $issues[] = 'Choose a deregistration refund policy before publishing this paid event.';
            }
            if ($policy === RefundPolicy::Custom) {
                if (! RefundPolicy::validTerms($event->refund_terms)) {
                    $issues[] = 'Enter valid custom refund percentages and cutoffs before publishing.';
                } elseif ($event->refund_terms['tiers'] !== [] && $event->scheduled_at === null) {
                    $issues[] = 'Set a scheduled start in the event time zone to use time-based refund cutoffs.';
                }
            }
        }

        $count = 0;
        foreach ($event->questions()->with(['options', 'images', 'category'])->orderBy('position')->lazy(100) as $question) {
            $count++;
            foreach ($this->questionIssues($event, $question, $verifyHashes) as $issue) {
                $issues[] = 'Question '.$count.': '.$issue;
            }
        }
        if ($count === 0) {
            $issues[] = 'Add at least one question before publishing.';
        }

        return ['question_count' => $count, 'issues' => $issues];
    }

    private function questionIssues(TriviaEvent $event, TriviaQuestion $question, bool $verifyHashes): array
    {
        $issues = [];
        if (trim($question->prompt) === '') {
            $issues[] = 'Question text is missing.';
        }
        if ($question->question_category_id !== null && $question->category?->trivia_event_id !== $event->id) {
            $issues[] = 'The category does not belong to this event.';
        }

        $reward = $question->correct_points;
        $penalty = $question->incorrect_penalty;
        if (($reward !== null || $penalty !== null) && ! $this->validScore($reward, $penalty)) {
            $issues[] = 'Scoring overrides must include a positive reward and a greater penalty.';
        }
        if ($question->time_limit_seconds !== null && ! $this->validTime($question->time_limit_seconds)) {
            $issues[] = 'Time limit must be between 1 and 3600 seconds.';
        }

        if ($question->images->count() > QuestionMedia::MAX_PROMPT_IMAGES) {
            $issues[] = 'Too many question images.';
        }
        foreach ($question->images as $index => $image) {
            if (! $this->validMedia($image->path, $image->mime, $image->size_bytes, $image->sha256, $verifyHashes)) {
                $issues[] = 'Question image '.($index + 1).' is missing or invalid. Restore or remove it.';
            }
        }

        $type = AnswerType::tryFrom((string) $question->getRawOriginal('answer_type'));
        if ($type === null) {
            $issues[] = 'The answer format is invalid.';

            return $issues;
        }

        if ($type === AnswerType::MultipleChoice) {
            if ($question->options->count() < 2 || $question->options->count() > 8) {
                $issues[] = 'Multiple choice requires two to eight options.';
            }
            if ($question->options->where('is_correct', true)->count() !== 1) {
                $issues[] = 'Select exactly one correct option.';
            }
            if ($question->exact_answer !== null) {
                $issues[] = 'An exact answer is set on a multiple-choice question.';
            }

            $seen = [];
            foreach ($question->options as $index => $option) {
                $label = trim($option->label ?? '');
                if ($label === '' && $option->image_path === null) {
                    $issues[] = 'Option '.($index + 1).' has neither text nor an image.';
                }
                if ($option->image_path !== null && ! $this->validMedia($option->image_path, $option->image_mime, $option->image_size_bytes, $option->image_sha256, $verifyHashes)) {
                    $issues[] = 'Option '.($index + 1).' image is missing or invalid. Restore or remove it.';
                }
                $key = serialize([$label, $option->image_sha256]);
                if (isset($seen[$key])) {
                    $issues[] = 'Answer options must be distinct in text or image.';
                }
                $seen[$key] = true;
            }
        } else {
            $rules = ['required', 'string', 'max:2000'];
            if ($type === AnswerType::Number) {
                $rules = [...$rules, 'max:100', 'regex:/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/'];
            } elseif ($type === AnswerType::Date) {
                $rules[] = 'date_format:Y-m-d';
            }
            if (Validator::make(['answer' => trim($question->exact_answer ?? '')], ['answer' => $rules])->fails()) {
                $issues[] = 'The exact answer is missing or invalid for its format.';
            }
            if ($question->options->isNotEmpty()) {
                $issues[] = 'Exact-answer questions must not contain multiple-choice options.';
            }
        }

        return array_values(array_unique($issues));
    }

    private function validScore(?int $reward, ?int $penalty): bool
    {
        return $reward !== null && $penalty !== null && $reward > 0 && $reward < $penalty && $penalty <= 1000000;
    }

    private function validTime(?int $seconds): bool
    {
        return $seconds !== null && $seconds >= 1 && $seconds <= 3600;
    }

    private function validMedia(string $path, ?string $mime, ?int $bytes, ?string $digest, bool $verifyHash): bool
    {
        if (preg_match('/\A[0-9a-f-]{36}\.(?:jpg|png|webp)\z/', $path) !== 1
            || ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || $bytes === null || $bytes < 1 || $bytes > 2097152
            || $digest === null || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            return false;
        }

        try {
            $disk = Storage::disk(QuestionMedia::DISK);

            if (! $disk->exists($path) || $disk->size($path) !== $bytes) {
                return false;
            }

            // Verify actual bytes at publication, not on every review page load.
            return ! $verifyHash || hash_equals($digest, hash('sha256', $disk->get($path)));
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
