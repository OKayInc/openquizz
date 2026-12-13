<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Scoring\RoundExposures;
use App\Domain\Scoring\Scoreboard;
use App\Jobs\ExpireLiveRound;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RoundClock
{
    public static function schedule(LiveRound $round, CarbonImmutable $deadline): void
    {
        $id = $round->id;
        $eventId = $round->trivia_event_id;
        DB::afterCommit(static function () use ($eventId, $id, $deadline): void {
            try {
                // Whole-second queue drivers must never consume the only expiry job too early.
                ExpireLiveRound::dispatch($eventId, $id)->delay($deadline->ceilSecond());
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    public static function open(TriviaEvent $event, LiveRound $round, Scoreboard $board): void
    {
        // Roster writes must not eat into a contestant's answer window.
        $round->contestant_count = RoundExposures::record($round, $board->roster($event));
        $now = CarbonImmutable::now();
        $round->state = QuestionState::Open;
        $round->opened_at = $now;
        $round->answer_deadline_at = $round->deadline_at = $now->addSeconds($round->duration_seconds);
        $round->save();
        $event->active_live_round_id = $round->id;
        $event->save();
        self::schedule($round, $round->deadline_at);
    }

    public static function close(LiveRound $round, CarbonImmutable $now): void
    {
        $round->state = QuestionState::Closed;
        $round->closed_at = $now;
        $round->deadline_at = $round->remaining_seconds = $round->remaining_us = null;
        $round->save();
    }

    public static function expire(TriviaEvent $event, LiveRound $round, CarbonImmutable $now): bool
    {
        if ($event->state !== EventState::Live || ! in_array($round->state, [QuestionState::Open, QuestionState::Closed], true)) {
            return false;
        }
        $changed = false;
        if ($round->state === QuestionState::Open && $round->deadline_at && $now->gte($round->deadline_at)) {
            self::close($round, $round->deadline_at);
            $changed = true;
        }
        if ($round->buzzer()) {
            $speaker = $round->attempts()->where('status', 'speaking')->first();
            if ($speaker?->speech_deadline && $now->gte($speaker->speech_deadline)) {
                $speaker->status = 'timeout';
                $speaker->correct = false;
                $speaker->answer_ms ??= $event->speaking_seconds * 1000;
                $speaker->speech_deadline = null;
                $speaker->save();
                $changed = true;
            }
        }

        return $changed;
    }

    public static function pause(LiveRound $round, CarbonImmutable $now): void
    {
        if ($round->state === QuestionState::Open) {
            $round->remaining_us = PlayRules::micros($now, $round->deadline_at);
            $round->remaining_seconds = (int) ceil($round->remaining_us / 1000000);
            $round->deadline_at = null;
            $round->save();
        }
        $speaker = $round->attempts()->where('status', 'speaking')->first();
        if ($speaker?->speech_deadline) {
            $speaker->speech_remaining_us = PlayRules::micros($now, $speaker->speech_deadline);
            $speaker->speech_deadline = null;
            $speaker->save();
        }
    }

    public static function resume(LiveRound $round, CarbonImmutable $now): void
    {
        if ($round->state === QuestionState::Open) {
            $round->answer_deadline_at = $round->deadline_at = $now->addMicroseconds($round->remaining_us ?? $round->remaining_seconds * 1000000);
            $round->remaining_us = $round->remaining_seconds = null;
            $round->save();
            self::schedule($round, $round->deadline_at);
        }
        $speaker = $round->attempts()->where('status', 'speaking')->first();
        if ($speaker && $speaker->speech_remaining_us !== null) {
            $speaker->speech_deadline = $now->addMicroseconds($speaker->speech_remaining_us);
            $speaker->speech_remaining_us = null;
            $speaker->save();
            self::schedule($round, $speaker->speech_deadline);
        }
    }
}
