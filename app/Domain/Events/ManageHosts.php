<?php

namespace App\Domain\Events;

use App\Domain\Identity\AuditLog;
use App\Models\HostInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ManageHosts
{
    public function create(User $actor, string $name): TriviaEvent
    {
        return DB::transaction(function () use ($actor, $name): TriviaEvent {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->mayCreateEvents(), 403);
            if ($actor->timezone === null) {
                throw ValidationException::withMessages(['timezone' => 'Choose your time zone before creating an event.']);
            }
            $event = new TriviaEvent(['name' => $name]);
            $event->creator()->associate($actor);
            $event->timezone = $actor->timezone;
            $event->state = EventState::Draft;
            $event->save();
            $event->hosts()->attach($actor);
            AuditLog::record('event.created', $actor, $event);

            return $event;
        });
    }

    public function rename(User $actor, TriviaEvent $event, string $name): void
    {
        DB::transaction(function () use ($actor, $event, $name): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless($event->state === EventState::Draft, 422);
            $event->update(['name' => $name]);
            AuditLog::record('event.renamed', $actor, $event);
        });
    }

    public function invite(User $actor, TriviaEvent $event, string $email): HostInvitation
    {
        return DB::transaction(function () use ($actor, $event, $email): HostInvitation {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('inviteHost', $event);
            if ($event->hosts()->where('users.email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'This person is already a host.']);
            }

            $invitation = $event->invitations()->where('email', $email)->first();
            if ($invitation?->isPending()) {
                return $invitation;
            }

            $invitation = $event->invitations()->updateOrCreate(
                ['email' => $email],
                ['invited_by' => $actor->id, 'status' => 'pending', 'expires_at' => now()->addDays(7)],
            );
            AuditLog::record('host.invited', $actor, $event, invitationId: $invitation->id);

            return $invitation;
        });
    }

    public function respond(User $actor, HostInvitation $invitation, bool $accept): void
    {
        DB::transaction(function () use ($actor, $invitation, $accept): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($invitation->trivia_event_id);
            $invitation = $event->invitations()->findOrFail($invitation->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail() && $actor->email === $invitation->email, 403);
            if (! $invitation->isPending()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer pending.']);
            }
            $inviter = User::find($invitation->invited_by);
            abort_unless($inviter && $inviter->can('inviteHost', $event), 403);
            if ($accept) {
                if ($event->registrations()->where('user_id', $actor->id)->exists()) {
                    throw ValidationException::withMessages(['invitation' => 'Withdraw your participant registration for this event before accepting its co-host invitation.']);
                }

                $event->hosts()->syncWithoutDetaching([$actor->id]);
            }
            $invitation->update(['status' => $accept ? 'accepted' : 'declined']);
            AuditLog::record($accept ? 'host.accepted' : 'host.declined', $actor, $event, $actor, $invitation->id);
        });
    }

    public function cancel(User $actor, TriviaEvent $event, HostInvitation $invitation): void
    {
        DB::transaction(function () use ($actor, $event, $invitation): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('inviteHost', $event);
            $invitation = $event->invitations()->findOrFail($invitation->id);
            if (! $invitation->isPending()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer pending.']);
            }
            $invitation->update(['status' => 'cancelled']);
            AuditLog::record('host.invitation_cancelled', $actor, $event, invitationId: $invitation->id);
        });
    }

    public function remove(User $actor, TriviaEvent $event, User $host): void
    {
        DB::transaction(function () use ($actor, $event, $host): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless($event->hosts()->whereKey($host->id)->exists(), 404);
            if ($event->hosts()->count() <= 1 || ($host->id === $event->created_by && ! $actor->fresh()->is_system_owner)) {
                throw ValidationException::withMessages(['host' => 'The creator and last host are protected.']);
            }
            $event->hosts()->detach($host->id);
            $event->invitations()->where('invited_by', $host->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            $event->participantInvitations()->where('invited_by', $host->id)->where('status', 'pending')->update(['status' => 'revoked']);
            AuditLog::record('host.removed', $actor, $event, $host);
        });
    }
}
