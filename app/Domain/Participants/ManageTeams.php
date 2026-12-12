<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Models\EventRegistration;
use App\Models\EventTeam;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManageTeams
{
    public function create(User $actor, TriviaEvent $event, string $name, ?string $registrationId = null): EventTeam
    {
        return DB::transaction(function () use ($actor, $event, $name, $registrationId): EventTeam {
            [$event, $actor] = $this->lockEvent($actor, $event);
            $registration = $event->registrations()->where('user_id', $actor->id)->first();
            $manager = Gate::forUser($actor)->allows('manage', $event);
            $joinsTeam = $registrationId !== null || ! $manager
                || ($registration !== null && ! ContestantEligibility::hasConflict($actor, $event));

            if ($joinsTeam) {
                $registration = $this->participant($actor, $event, $registrationId);
                if ($registration->event_team_id !== null) {
                    throw ValidationException::withMessages(['team' => 'Leave your current team before creating another team.']);
                }
            }

            $team = $this->createTeam($actor, $event, $name);
            if ($joinsTeam) {
                $this->membership($actor, $event, $registration, $team, 'team.joined');
            }
            LobbyUpdates::notify($event);

            return $team;
        });
    }

    public function join(User $actor, TriviaEvent $event, string $token, ?string $registrationId = null): EventTeam
    {
        return DB::transaction(function () use ($actor, $event, $token, $registrationId): EventTeam {
            [$event, $actor] = $this->lockEvent($actor, $event);
            $registration = $this->participant($actor, $event, $registrationId);
            $token = strtolower(trim($token));
            abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 404);
            $team = $event->teams()->where('join_token', $token)->firstOrFail();
            if ($registration->event_team_id !== null && $registration->event_team_id !== $team->id) {
                throw ValidationException::withMessages(['team' => 'Leave your current team before joining another one.']);
            }
            if ($this->membership($actor, $event, $registration, $team, 'team.joined')) {
                LobbyUpdates::notify($event);
            }

            return $team;
        });
    }

    public function leave(User $actor, TriviaEvent $event, string $registrationId, ?string $expectedTeamId = null): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $expectedTeamId): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            // A historical host conflict does not prevent clearing an existing membership.
            $registration = $event->registrations()->where('user_id', $actor->id)->findOrFail($registrationId);
            if ($expectedTeamId !== null && $registration->event_team_id !== null && $registration->event_team_id !== $expectedTeamId) {
                throw ValidationException::withMessages(['team' => 'Your team changed. Reload the lobby before confirming that you want to leave.']);
            }
            if ($this->membership($actor, $event, $registration, null, 'team.left')) {
                LobbyUpdates::notify($event);
            }
        });
    }

    public function assign(User $actor, TriviaEvent $event, string $registrationId, ?string $teamId): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $teamId): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            Gate::forUser($actor)->authorize('manage', $event);
            $registration = $event->registrations()->with('user')->findOrFail($registrationId);
            $team = $teamId === null ? null : $event->teams()->findOrFail($teamId);
            if ($team !== null) {
                $this->eligible($registration->user, $event);
            }
            if ($this->membership($actor, $event, $registration, $team, $team === null ? 'team.unassigned' : 'team.assigned')) {
                LobbyUpdates::notify($event);
            }
        });
    }

    public function createAndAssign(User $actor, TriviaEvent $event, string $registrationId, string $name): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $name): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            Gate::forUser($actor)->authorize('manage', $event);
            $registration = $event->registrations()->with('user')->findOrFail($registrationId);
            $this->eligible($registration->user, $event);

            $team = $this->createTeam($actor, $event, $name);
            $this->membership($actor, $event, $registration, $team, 'team.assigned');
            LobbyUpdates::notify($event);
        });
    }

    public function appointCaptain(User $actor, TriviaEvent $event, EventTeam $team, string $registrationId): void
    {
        DB::transaction(function () use ($actor, $event, $team, $registrationId): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = $actor->fresh();
            Gate::forUser($actor)->authorize('manage', $event);
            abort_unless($event->participation_mode === ParticipationMode::Team && ! $event->payment_required, 422);
            $team = $event->teams()->findOrFail($team->id);
            $entry = $event->registrations()->where('event_team_id', $team->id)->with('user')->findOrFail($registrationId);
            $this->eligible($entry->user, $event);
            if ($event->state !== EventState::Scheduled) {
                abort_unless(ParticipantCheckIn::betweenQuestions($event) && $entry->checked_in_at !== null,
                    422, 'During play, change captains between questions and choose a checked-in teammate.');
            }
            if ($team->captain_user_id === $entry->user_id) {
                return;
            }
            $team->captain_user_id = $entry->user_id;
            $team->save();
            AuditLog::record('team.captain_assigned', $actor, $event, $entry->user);
            LobbyUpdates::notify($event, refreshGame: true);
        });
    }

    /** Called under the event lock when a member leaves, transfers or deregisters. */
    public static function clearCaptain(TriviaEvent $event, EventRegistration $entry): void
    {
        if ($entry->event_team_id !== null) {
            $event->teams()->whereKey($entry->event_team_id)->where('captain_user_id', $entry->user_id)
                ->update(['captain_user_id' => null]);
        }
    }

    public function rename(User $actor, TriviaEvent $event, EventTeam $team, string $name): void
    {
        DB::transaction(function () use ($actor, $event, $team, $name): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            Gate::forUser($actor)->authorize('manage', $event);
            $team = $event->teams()->findOrFail($team->id);
            [$name, $key] = $this->name($event, $name, $team);
            if ($team->name === $name) {
                return;
            }
            $team->name = $name;
            $team->name_key = $key;
            $team->save();
            AuditLog::record('team.renamed', $actor, $event);
            LobbyUpdates::notify($event);
        });
    }

    public function disband(User $actor, TriviaEvent $event, EventTeam $team): void
    {
        DB::transaction(function () use ($actor, $event, $team): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            Gate::forUser($actor)->authorize('manage', $event);
            $team = $event->teams()->findOrFail($team->id);
            foreach ($team->registrations()->with('user')->lazyById(200) as $registration) {
                $this->membership($actor, $event, $registration, null, 'team.unassigned');
            }
            $team->delete();
            AuditLog::record('team.disbanded', $actor, $event);
            LobbyUpdates::notify($event);
        });
    }

    public function rotateLink(User $actor, TriviaEvent $event, EventTeam $team): void
    {
        DB::transaction(function () use ($actor, $event, $team): void {
            [$event, $actor] = $this->lockEvent($actor, $event);
            $team = $event->teams()->findOrFail($team->id);
            if (! Gate::forUser($actor)->allows('manage', $event)) {
                $registration = $this->participant($actor, $event);
                abort_unless($registration->event_team_id === $team->id, 403);
            }
            $team->join_token = bin2hex(random_bytes(32));
            $team->save();
            AuditLog::record('team.link_rotated', $actor, $event);
            LobbyUpdates::notify($event);
        });
    }

    /** @return array{TriviaEvent, User} */
    private function lockEvent(User $actor, TriviaEvent $event): array
    {
        $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($actor->hasVerifiedEmail(), 403);
        abort_unless(
            $event->state === EventState::Scheduled
                && $event->participation_mode === ParticipationMode::Team
                && ! $event->payment_required,
            422,
            'Teams can be changed only in scheduled, free team events.'
        );

        return [$event, $actor];
    }

    private function participant(User $actor, TriviaEvent $event, ?string $registrationId = null): EventRegistration
    {
        $this->eligible($actor, $event);
        $registration = $event->registrations()->where('user_id', $actor->id)->firstOrFail();
        if ($registrationId !== null && $registration->id !== $registrationId) {
            throw ValidationException::withMessages(['registration_id' => 'Your registration changed. Reload the lobby before changing teams.']);
        }

        return $registration;
    }

    private function eligible(User $participant, TriviaEvent $event): void
    {
        abort_unless($participant->hasVerifiedEmail(), 403, 'The participant must verify their email address before joining a team.');
        abort_if(ContestantEligibility::hasConflict($participant, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);
    }

    private function createTeam(User $actor, TriviaEvent $event, string $name): EventTeam
    {
        [$name, $key] = $this->name($event, $name);
        $team = new EventTeam;
        $team->event()->associate($event);
        $team->creator()->associate($actor);
        $team->name = $name;
        $team->name_key = $key;
        $team->join_token = bin2hex(random_bytes(32));
        $team->save();
        AuditLog::record('team.created', $actor, $event);

        return $team;
    }

    /** @return array{string, string} */
    private function name(TriviaEvent $event, string $name, ?EventTeam $except = null): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:100']])->validate();
        // A fixed-width key also keeps uniqueness independent of database accent collations.
        $key = hash('sha256', Str::lower($name));
        $existing = $event->teams()->where('name_key', $key);
        if ($except !== null) {
            $existing->whereKeyNot($except->id);
        }
        if ($existing->exists()) {
            throw ValidationException::withMessages(['name' => 'A team with this name already exists in this event.']);
        }

        return [$name, $key];
    }

    private function membership(User $actor, TriviaEvent $event, EventRegistration $registration, ?EventTeam $team, string $action): bool
    {
        abort_unless($registration->trivia_event_id === $event->id && ($team === null || $team->trivia_event_id === $event->id), 404);
        if ($registration->event_team_id === $team?->id) {
            return false;
        }
        self::clearCaptain($event, $registration);
        if ($team !== null && $team->captain_user_id === null && $team->created_by === $registration->user_id) {
            $team->captain_user_id = $registration->user_id;
            $team->save();
        }
        $registration->team()->associate($team);
        $registration->checked_in_at = null;
        $registration->checked_in_by = null;
        $registration->save();
        AuditLog::record($action, $actor, $event, $registration->user);

        return true;
    }
}
