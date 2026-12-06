<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Identity\AccountRules;
use App\Domain\Identity\AuditLog;
use App\Models\EventRegistration;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class RegisterParticipant
{
    public static function isPubliclyAvailable(TriviaEvent $event): bool
    {
        return $event->state === EventState::Scheduled
            && $event->visibility === EventVisibility::Public;
    }

    public static function isOpenForEnrollment(TriviaEvent $event, bool $invited = false): bool
    {
        return $event->state === EventState::Scheduled
            && ($invited || $event->visibility === EventVisibility::Public)
            && $event->participation_mode === ParticipationMode::Individual
            && ! $event->payment_required;
    }

    public function enroll(User $actor, TriviaEvent $event, ?string $password, ?ParticipantInvitation $invitation = null): EventRegistration
    {
        return DB::transaction(function () use ($actor, $event, $password, $invitation): EventRegistration {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            if ($invitation === null) {
                abort_unless($actor->hasVerifiedEmail(), 403);
                abort_unless(self::isPubliclyAvailable($event), 404);
                abort_unless(self::isOpenForEnrollment($event), 422, 'Registration is not available for this event.');
                abort_if(ContestantEligibility::hasConflict($actor, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);
            } else {
                $invitation = $event->participantInvitations()->findOrFail($invitation->id);
                $invitation->setRelation('event', $event);
                (new ManageParticipantInvitations)->review($actor, $invitation);
            }

            $registration = $this->register($actor, $event, $password);
            // Signing up publicly also fulfills an outstanding invitation for this email.
            $invitation ??= $event->participantInvitations()->where('email', AccountRules::email($actor->email))
                ->where('status', 'pending')->where('expires_at', '>', now())->first();
            if ($invitation !== null) {
                $invitation->status = 'accepted';
                $invitation->save();
                AuditLog::record('participant.invitation_accepted', $actor, $event, $actor, $invitation->id);
            }

            return $registration;
        });
    }

    private function register(User $actor, TriviaEvent $event, ?string $password): EventRegistration
    {
        $registration = $event->registrations()->where('user_id', $actor->id)->first();
        if ($registration !== null) {
            return $registration;
        }

        $passwordSatisfied = $event->password_hash === null
            || ($password !== null && strlen($password) <= 72 && Hash::check($password, $event->password_hash));

        // No payment provider or trusted payment entitlement exists before M7.
        if (! $event->admissionRules()->permits(false, $passwordSatisfied)) {
            throw ValidationException::withMessages(['password' => 'The event password is incorrect.']);
        }

        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($actor);
        $registration->save();
        AuditLog::record('participant.registered', $actor, $event, $actor);

        return $registration;
    }

    public function withdraw(User $actor, TriviaEvent $event, ?string $registrationId = null, ?string $refundQuote = null): void
    {
        (new DeregisterParticipants)->withdraw($actor, $event, $registrationId, $refundQuote);
    }
}
