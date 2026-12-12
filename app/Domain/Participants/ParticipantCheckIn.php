<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ParticipantCheckIn
{
    public function setOpen(User $actor, TriviaEvent $event, bool $open): void
    {
        DB::transaction(function () use ($actor, $event, $open): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            $this->assertScheduled($event);
            abort_if($event->payment_required, 422, 'Paid check-in requires verified payment entitlements.');
            if ($event->check_in_open === $open) {
                return;
            }
            $event->check_in_open = $open;
            $event->save();
            AuditLog::record($open ? 'participant.check_in_opened' : 'participant.check_in_closed', $actor, $event);
            LobbyUpdates::notify($event);
        });
    }

    public static function betweenQuestions(TriviaEvent $event): bool
    {
        return in_array($event->state, [EventState::Live, EventState::Paused], true)
            && ! $event->payment_required
            && ! $event->liveRounds()->whereIn('state', ['open', 'closed'])->exists()
            && $event->liveRounds()->where('state', 'pending')->where('is_tiebreaker', false)->exists();
    }

    public function mark(User $actor, TriviaEvent $event, string $registrationId, bool $present = true): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $present): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            if ($event->state !== EventState::Scheduled) {
                abort_unless($present && self::betweenQuestions($event), 422, 'Late check-in is available only between regular questions.');
            }
            $registration = $event->registrations()->with('user')->findOrFail($registrationId);
            if ($present) {
                $this->assertEligible($registration, $event);
            }
            $this->save($actor, $event, $registration, $present);
        });
    }

    public function checkIn(User $actor, TriviaEvent $event, string $registrationId, ?string $expectedTeamId = null): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $expectedTeamId): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail(), 403);
            $this->assertScheduled($event);
            $registration = $event->registrations()->where('user_id', $actor->id)->findOrFail($registrationId);
            $registration->setRelation('user', $actor);
            $this->assertEligible($registration, $event);
            if ($registration->event_team_id !== $expectedTeamId) {
                throw ValidationException::withMessages(['team' => 'Your team changed. Reload the lobby and confirm check-in for your current team.']);
            }
            // Replaying a successful check-in never changes its original timestamp.
            if ($registration->checked_in_at !== null) {
                return;
            }
            if (! $event->check_in_open) {
                throw ValidationException::withMessages(['check_in' => 'The host has not opened check-in.']);
            }
            $this->save($actor, $event, $registration, true);
        });
    }

    private function assertScheduled(TriviaEvent $event): void
    {
        abort_unless($event->state === EventState::Scheduled, 422, 'Check-in changes are available before the event starts.');
    }

    private function assertEligible(EventRegistration $registration, TriviaEvent $event): void
    {
        $user = $registration->user;
        abort_unless($user->hasVerifiedEmail(), 403);
        abort_if(ContestantEligibility::hasConflict($user, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);
        abort_if($event->payment_required, 422, 'Paid check-in requires verified payment entitlements.');
        if ($event->participation_mode === ParticipationMode::Team
            && ($registration->event_team_id === null || ! $event->teams()->whereKey($registration->event_team_id)->exists())) {
            throw ValidationException::withMessages(['team' => 'Join a team before checking in.']);
        }
    }

    private function save(User $actor, TriviaEvent $event, EventRegistration $registration, bool $present): void
    {
        if (($registration->checked_in_at !== null) === $present) {
            return;
        }
        $registration->checked_in_at = $present ? now() : null;
        $registration->checked_in_by = $present ? $actor->id : null;
        $registration->save();
        AuditLog::record($present ? 'participant.checked_in' : 'participant.check_in_undone', $actor, $event, $registration->user);
        LobbyUpdates::notify($event, refreshGame: true);
    }
}
