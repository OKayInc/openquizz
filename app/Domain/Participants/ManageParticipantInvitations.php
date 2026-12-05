<?php

namespace App\Domain\Participants;

use App\Domain\Identity\AccountRules;
use App\Domain\Identity\AuditLog;
use App\Models\EventRegistration;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ManageParticipantInvitations
{
    public static function supports(TriviaEvent $event): bool
    {
        return RegisterParticipant::isOpenForEnrollment($event, invited: true);
    }

    public function issue(User $actor, TriviaEvent $event, string $email): ParticipantInvitation
    {
        return DB::transaction(function () use ($actor, $event, $email): ParticipantInvitation {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless(self::supports($event), 422, 'Participant invitations are available for scheduled, free individual events.');

            $email = AccountRules::email($email);
            $recipient = User::where('email', $email)->first();
            if ($recipient && ContestantEligibility::hasConflict($recipient, $event)) {
                throw ValidationException::withMessages(['email' => ContestantEligibility::CONFLICT_MESSAGE]);
            }
            if ($recipient && $event->registrations()->where('user_id', $recipient->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'This participant is already registered.']);
            }

            $pending = $event->participantInvitations()->where('email', $email)
                ->where('status', 'pending')->where('expires_at', '>', now())->first();
            if ($pending !== null) {
                if ($pending->inviter?->can('manage', $event)) {
                    return $pending;
                }
                $pending->status = 'revoked';
                $pending->save();
            }

            $invitation = new ParticipantInvitation;
            $invitation->event()->associate($event);
            $invitation->inviter()->associate($actor);
            $invitation->email = $email;
            $invitation->status = 'pending';
            $invitation->expires_at = now()->addDays(7);
            $invitation->save();
            AuditLog::record('participant.invited', $actor, $event, $recipient, $invitation->id);

            return $invitation;
        });
    }

    public function revoke(User $actor, TriviaEvent $event, ParticipantInvitation $invitation): void
    {
        DB::transaction(function () use ($actor, $event, $invitation): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            $invitation = $event->participantInvitations()->findOrFail($invitation->id);
            if (! $invitation->isPending()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer pending.']);
            }
            $invitation->status = 'revoked';
            $invitation->save();
            AuditLog::record('participant.invitation_revoked', $actor, $event, invitationId: $invitation->id);
        });
    }

    public function review(User $actor, ParticipantInvitation $invitation): TriviaEvent
    {
        abort_unless(
            $actor->hasVerifiedEmail() && AccountRules::email($actor->email) === $invitation->email,
            403,
            'Sign in with the verified email address that received this invitation.'
        );
        $event = $invitation->event;
        abort_unless(
            $invitation->isPending() && self::supports($event) && $invitation->inviter?->can('manage', $event),
            410,
            'This invitation is no longer available. Check your registrations or ask the event host for a new invitation.'
        );
        abort_if(ContestantEligibility::hasConflict($actor, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);

        return $event;
    }

    public function accept(User $actor, ParticipantInvitation $invitation, ?string $password): EventRegistration
    {
        return (new RegisterParticipant)->enroll($actor, $invitation->event, $password, $invitation);
    }
}
