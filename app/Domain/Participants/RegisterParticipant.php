<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Identity\AuditLog;
use App\Models\EventRegistration;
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

    public static function isOpenForEnrollment(TriviaEvent $event): bool
    {
        return self::isPubliclyAvailable($event)
            && $event->participation_mode === ParticipationMode::Individual
            && ! $event->payment_required;
    }

    public function enroll(User $actor, TriviaEvent $event, ?string $password): EventRegistration
    {
        return DB::transaction(function () use ($actor, $event, $password): EventRegistration {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail(), 403);
            abort_unless(self::isPubliclyAvailable($event), 404);
            abort_unless(self::isOpenForEnrollment($event), 422, 'Registration is not available for this event.');
            abort_if(ContestantEligibility::hasConflict($actor, $event), 403, ContestantEligibility::CONFLICT_MESSAGE);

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
        });
    }

    public function withdraw(User $actor, TriviaEvent $event): void
    {
        DB::transaction(function () use ($actor, $event): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail(), 403);
            abort_unless(self::isPubliclyAvailable($event), 404);

            if ($event->registrations()->where('user_id', $actor->id)->delete() > 0) {
                AuditLog::record('participant.withdrew', $actor, $event, $actor);
            }
        });
    }
}
