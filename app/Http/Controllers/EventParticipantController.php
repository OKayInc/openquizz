<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Participants\DeregisterParticipants;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class EventParticipantController extends Controller
{
    public function destroy(Request $request, TriviaEvent $event, string $registration, DeregisterParticipants $service): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate([
            'confirm_removal' => ['accepted'],
            'refund_quote' => ['sometimes', 'string', 'max:255'],
        ]);
        $service->remove($request->user(), $event, $registration, $input['refund_quote'] ?? null);

        return redirect()->to(route('events.show', $event).'#participants')
            ->with('status', 'Participant deregistered.');
    }

    public function confirmClear(TriviaEvent $event): Response
    {
        Gate::authorize('manage', $event);
        abort_unless($event->state === EventState::Scheduled, 422);

        $asOf = now()->toImmutable();

        return response()->view('events.confirm-deregistration', [
            'event' => $event,
            'refundAsOf' => $asOf,
            'preview' => DeregisterParticipants::preview($event, $asOf),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function clear(Request $request, TriviaEvent $event, DeregisterParticipants $service): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate([
            'confirm_removal' => ['accepted'],
            'snapshot' => ['required', 'string', 'max:255'],
        ]);
        $removed = $service->removeAll($request->user(), $event, $input['snapshot']);

        return redirect()->to(route('events.show', $event).'#participants')
            ->with('status', trans_choice('{0} No participants to deregister.|{1} 1 participant deregistered.|[2,*] :count participants deregistered.', $removed, ['count' => $removed]));
    }
}
