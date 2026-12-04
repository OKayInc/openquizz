<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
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
            ->paginate(20, ['id', 'name', 'scheduled_at', 'participation_mode', 'payment_required', 'admission_price_minor', 'admission_currency']);

        return response()->view('participants.index', ['events' => $events])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(TriviaEvent $event): Response
    {
        abort_unless(RegisterParticipant::isPubliclyAvailable($event), 404);

        return response()->view('participants.show', [
            'event' => $event,
            'available' => RegisterParticipant::isOpenForEnrollment($event),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function form(Request $request, TriviaEvent $event): Response|RedirectResponse
    {
        abort_unless(RegisterParticipant::isPubliclyAvailable($event), 404);
        abort_unless(RegisterParticipant::isOpenForEnrollment($event), 422);
        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }

        return response()->view('participants.register', [
            'event' => $event,
            'registered' => $event->registrations()->where('user_id', $request->user()->id)->exists(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TriviaEvent $event, RegisterParticipant $registration): RedirectResponse
    {
        $input = $request->validate(['password' => ['nullable', 'string', 'max:72']]);
        $registration->enroll($request->user(), $event, $input['password'] ?? null);

        return redirect()->route('participants.form', $event)->with('status', 'You are registered for this event.');
    }

    public function destroy(Request $request, TriviaEvent $event, RegisterParticipant $registration): RedirectResponse
    {
        $request->validate(['confirm_withdrawal' => ['accepted']]);
        $registration->withdraw($request->user(), $event);

        return redirect()->route('participants.show', $event)->with('status', 'Your registration has been withdrawn.');
    }
}
