<?php

namespace App\Domain\Gameplay;

use App\Domain\Participants\ParticipantLobby;
use App\Domain\Participants\ParticipationMode;
use App\Models\LiveRound;
use App\Models\PlayAttempt;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;

final class PlayRules
{
    /** An owner entering another host's game as a contestant uses the player view. */
    public static function isHost(User $user, TriviaEvent $event): bool
    {
        return $user->can('manage', $event)
            && ! ($user->is_system_owner && ParticipantLobby::canView($user, $event));
    }

    public static function authorizeHost(User $user, TriviaEvent $event): void
    {
        abort_unless(self::isHost($user, $event), 403);
    }

    public static function identity(TriviaEvent $event, ?LiveRound $round, User $user): array
    {
        abort_unless(ParticipantLobby::canView($user, $event), 403);
        $registration = $event->registrations()->where('user_id', $user->id)->firstOrFail();
        $team = $event->participation_mode === ParticipationMode::Team;
        $id = $team ? $registration->event_team_id : $user->id;
        if (! $registration->checked_in_at || ! $id) {
            return ['spectator', null];
        }
        if ($round?->is_tiebreaker && ! in_array($id, $round->eligible_ids ?? [], true)) {
            return ['eliminated', $id];
        }
        if ($team && $event->team_answer_mode === 'captain') {
            return [$registration->team->captain_user_id === $user->id ? 'captain' : 'member', $id];
        }

        return ['player', $id];
    }

    /** Used for both the UI projection and the authoritative write under the event lock. */
    public static function permissions(TriviaEvent $event, ?LiveRound $round, string $role, ?PlayAttempt $attempt, ?User $actor, CarbonImmutable $now): array
    {
        $open = $actor && $round && $round->state === QuestionState::Open && $round->deadline_at
            && (new AnswerWindow($round->opened_at, $round->deadline_at))->accepts($event->state, $round->state, $now);
        $official = $open && in_array($role, ['player', 'captain'], true);
        $lockedTeam = $event->participation_mode === ParticipationMode::Team && $event->team_answer_mode === 'any';
        $canEnter = ! $attempt || ($attempt->user_id === $actor?->id && (! $lockedTeam || $attempt->answer === null));
        $waiting = ! $attempt || $attempt->status === 'queued';

        return [
            'can_buzz' => $official && $round->buzzer() && ! $attempt,
            'can_submit' => $official && $canEnter && (! $round->buzzer() || ($round->phone() && $attempt && $waiting)),
            'can_suggest' => $open && $role === 'member' && (! $round->buzzer() || $waiting),
        ];
    }

    public static function won(LiveRound $round): bool
    {
        return $round->buzzer() && $round->attempts()->where('status', 'judged')->where('correct', true)->exists();
    }

    public static function readyToReveal(LiveRound $round): bool
    {
        return ! $round->buzzer() || self::won($round) || ! $round->attempts()->where('status', '!=', 'judged')->exists();
    }

    public static function micros(CarbonImmutable $from, CarbonImmutable $until): int
    {
        return max(0, (int) $from->diffInMicroseconds($until, false));
    }

    public static function elapsed(LiveRound $round, CarbonImmutable $now): int
    {
        // Derive elapsed time from the remaining active clock, excluding pauses.
        return max(0, intdiv($round->duration_seconds * 1000000 - self::micros($now, $round->deadline_at), 1000));
    }
}
