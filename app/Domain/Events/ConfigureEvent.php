<?php

namespace App\Domain\Events;

use App\Domain\Billing\AdmissionPrice;
use App\Domain\Identity\AuditLog;
use App\Domain\Scoring\ScoreRules;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class ConfigureEvent
{
    public function update(User $actor, TriviaEvent $event, array $settings): void
    {
        DB::transaction(function () use ($actor, $event, $settings): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless($event->state === EventState::Draft, 422);

            $score = new ScoreRules((int) $settings['correct_points'], (int) $settings['incorrect_penalty']);
            $password = $settings['password'] ?? null;
            if ($settings['password_required']) {
                if ($password !== null) {
                    $event->password_hash = Hash::make($password);
                } elseif ($event->password_hash === null) {
                    throw ValidationException::withMessages(['password' => 'Set a password to enable password protection.']);
                }
            } else {
                $event->password_hash = null;
            }

            $event->description = $settings['description'] ?? null;
            $timezone = $settings['timezone'] ?? $event->timezone;
            $event->scheduled_at = EventSchedule::resolveStart($event, $settings['scheduled_at'] ?? null, $timezone, $settings['scheduled_occurrence'] ?? null);
            $event->timezone = $timezone;
            $event->visibility = $settings['visibility'];
            $event->payment_required = (bool) $settings['payment_required'];
            $event->admission_price_minor = $event->payment_required && isset($settings['admission_price'])
                ? AdmissionPrice::toMinor($settings['admission_price'])
                : null;
            $event->admission_currency = $event->payment_required ? ($settings['admission_currency'] ?? null) : null;
            if (! $event->payment_required) {
                $event->refund_policy = null;
                $event->refund_terms = null;
            } elseif (array_key_exists('refund_policy', $settings)) {
                $event->refund_policy = $settings['refund_policy'];
                $event->refund_terms = $settings['refund_terms'] ?? null;
            }
            $event->participation_mode = $settings['participation_mode'];
            $event->answer_mode = $settings['answer_mode'];
            $event->scoring_mode = $settings['scoring_mode'] ?? $event->scoring_mode;
            $event->team_answer_mode = $settings['team_answer_mode'] ?? $event->team_answer_mode;
            $event->allow_ties = $settings['allow_ties'] ?? $event->allow_ties;
            $event->speaking_seconds = $settings['speaking_seconds'] ?? $event->speaking_seconds;
            $event->correct_points = $score->correctPoints;
            $event->incorrect_penalty = $score->incorrectPenalty;
            $event->question_time_limit_seconds = (int) $settings['question_time_limit_seconds'];
            $event->save();
            AuditLog::record('event.configured', $actor, $event);
        });
    }
}
