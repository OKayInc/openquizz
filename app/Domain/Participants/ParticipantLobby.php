<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Support\ViewerTime;

final class ParticipantLobby
{
    public static function canView(User $user, TriviaEvent $event): bool
    {
        return $user->hasVerifiedEmail()
            && $event->state !== EventState::Draft
            && $event->registrations()->where('user_id', $user->id)->exists()
            && ! ContestantEligibility::hasConflict($user, $event);
    }

    public function registration(User $user, TriviaEvent $event): EventRegistration
    {
        abort_unless($user->hasVerifiedEmail(), 403);
        abort_if($event->state === EventState::Draft, 404);
        $registration = $event->registrations()->where('user_id', $user->id)->firstOrFail();
        abort_if(ContestantEligibility::hasConflict($user, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);

        return $registration;
    }

    /** Explicit allowlist: no questions, answer keys, other teams, emails or scores. */
    public function snapshot(User $user, TriviaEvent $event, string $timezone): array
    {
        $registration = $this->registration($user, $event);
        $team = $registration->event_team_id === null ? null : $event->teams()->find($registration->event_team_id);
        $canChange = $event->state === EventState::Scheduled && ! $event->payment_required;
        $teamEvent = $event->participation_mode === ParticipationMode::Team;

        return [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
                'state' => $event->state->value,
                'start_label' => $event->scheduled_at === null ? 'The host will start this event manually.' : ViewerTime::format($event->scheduled_at, $timezone),
                'participation_mode' => $event->participation_mode->value,
                'check_in_open' => $event->check_in_open,
            ],
            'registration' => [
                'id' => $registration->id,
                'checked_in_at' => $registration->checked_in_at?->toIso8601String(),
                'checked_in_label' => $registration->checked_in_at === null ? null : ViewerTime::format($registration->checked_in_at, $timezone, true),
            ],
            'team' => $team === null ? null : [
                'id' => $team->id,
                'name' => $team->name,
                'join_token' => $team->join_token,
                'join_url' => $team->joinUrl(),
                'members' => $team->registrations()->where('trivia_event_id', $event->id)
                    ->join('users', 'users.id', '=', 'event_registrations.user_id')
                    ->orderBy('users.name')->orderBy('users.id')->get(['users.name', 'users.id as member_id'])
                    ->map(fn ($member): array => ['name' => $member->name, 'captain' => $team->captain_user_id === $member->member_id])->all(),
                'rotate_url' => route('participants.teams.rotate', [$event, $team]),
            ],
            'can' => [
                'change_team' => $canChange && $teamEvent,
                'check_in' => $canChange && $event->check_in_open && $registration->checked_in_at === null && (! $teamEvent || $team !== null),
                'rotate_team_link' => $canChange && $teamEvent && $team !== null,
            ],
            'links' => [
                'registration' => $event->state === EventState::Scheduled ? route('participants.form', $event) : null,
                'dashboard' => route('dashboard'),
                'team_create' => route('participants.teams.store', $event),
                'team_join' => route('participants.teams.join', $event),
                'team_leave' => route('participants.teams.leave', $event),
                'check_in' => route('participants.check-in', $event),
            ],
            'synced_at' => now()->toIso8601String(),
        ];
    }
}
