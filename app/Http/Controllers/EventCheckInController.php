<?php

namespace App\Http\Controllers;

use App\Domain\Participants\ParticipantCheckIn;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EventCheckInController extends Controller
{
    public function update(Request $request, TriviaEvent $event, ParticipantCheckIn $checkIn): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['check_in_open' => ['required', 'boolean']]);
        $checkIn->setOpen($request->user(), $event, (bool) $input['check_in_open']);

        return redirect()->to(route('events.show', $event).'#participants')
            ->with('status', $input['check_in_open'] ? 'Participant check-in is open.' : 'Participant check-in is closed.');
    }

    public function mark(Request $request, TriviaEvent $event, string $registration, ParticipantCheckIn $checkIn): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['present' => ['required', 'boolean']]);
        $checkIn->mark($request->user(), $event, $registration, (bool) $input['present']);

        return redirect()->to(route('events.show', $event).'#participants')->with('status', 'Participant check-in updated.');
    }
}
