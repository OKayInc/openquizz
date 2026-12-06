<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Participants\ContestantEligibility;
use App\Domain\Participants\DeregisterParticipants;
use App\Domain\Participants\RegisterParticipant;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ParticipantRegistrationController extends Controller
{
    public function index(): Response
    {
        $events = TriviaEvent::query()
            ->where('state', EventState::Scheduled->value)
            ->where('visibility', EventVisibility::Public->value)
            ->orderBy('scheduled_at')->orderBy('id')
            ->paginate(20, ['id', 'name', 'scheduled_at', 'timezone', 'participation_mode', 'payment_required', 'admission_price_minor', 'admission_currency']);

        return response()->view('participants.index', ['events' => $events])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, TriviaEvent $event): Response
    {
        abort_unless(RegisterParticipant::isPubliclyAvailable($event), 404);

        $available = RegisterParticipant::isOpenForEnrollment($event);
        $user = $request->user();
        $registered = $user !== null && $event->registrations()->where('user_id', $user->id)->exists();
        $conflict = $user !== null && ($available || $registered) && ContestantEligibility::hasConflict($user, $event);

        return response()->view('participants.show', [
            'event' => $event,
            'available' => $available,
            'conflictMessage' => $conflict ? ContestantEligibility::CONFLICT_MESSAGE : null,
            'registered' => $registered,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function form(Request $request, TriviaEvent $event): Response|RedirectResponse
    {
        abort_unless($event->state === EventState::Scheduled, 404);
        $user = $request->user();
        $registrationId = $event->registrations()->where('user_id', $user->id)->value('id');
        if ($registrationId === null) {
            abort_unless(RegisterParticipant::isPubliclyAvailable($event), 404);
            abort_unless(RegisterParticipant::isOpenForEnrollment($event), 422);
        }
        if (! $user->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }

        return response()->view('participants.register', [
            'event' => $event,
            'registrationId' => $registrationId,
            'publicEvent' => RegisterParticipant::isPubliclyAvailable($event),
            'refundAsOf' => now()->toImmutable(),
            'conflictMessage' => ContestantEligibility::hasConflict($user, $event) ? ContestantEligibility::CONFLICT_MESSAGE : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TriviaEvent $event, RegisterParticipant $registration): RedirectResponse
    {
        $input = $request->validate(['password' => ['nullable', 'string', 'max:72']]);
        $registration->enroll($request->user(), $event, $input['password'] ?? null);

        return redirect()->to(ParticipantEntryController::afterRegistration($request, $event))->with('status', 'You are registered for this event.');
    }

    public function destroy(Request $request, TriviaEvent $event, DeregisterParticipants $deregistration): RedirectResponse
    {
        $input = $request->validate([
            'confirm_withdrawal' => ['accepted'],
            'registration_id' => ['sometimes', 'uuid'],
            'refund_quote' => ['sometimes', 'string', 'max:255'],
        ]);
        $removed = $deregistration->withdraw($request->user(), $event, $input['registration_id'] ?? null, $input['refund_quote'] ?? null);
        $redirect = RegisterParticipant::isPubliclyAvailable($event)
            ? redirect()->route('participants.show', $event)
            : redirect()->route('dashboard');

        return $redirect->with('status', $removed ? 'Your registration has been withdrawn.' : 'No matching registration was withdrawn.');
    }
}
