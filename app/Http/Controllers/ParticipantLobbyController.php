<?php

namespace App\Http\Controllers;

use App\Domain\Participants\ParticipantCheckIn;
use App\Domain\Participants\ParticipantLobby;
use App\Models\TriviaEvent;
use App\Support\ViewerTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ParticipantLobbyController extends Controller
{
    public function show(Request $request, TriviaEvent $event, ParticipantLobby $lobby): Response
    {
        // Keep one consistent read transaction without blocking host writes or check-in.
        return DB::transaction(function () use ($request, $event, $lobby): Response {
            $event = TriviaEvent::query()->findOrFail($event->id);
            $registration = $lobby->registration($request->user(), $event)->load('team');

            return response()->view('participants.lobby', [
                'event' => $event,
                'registration' => $registration,
                'snapshot' => $lobby->snapshot($request->user(), $event, ViewerTime::zone($request)),
                'stateUrl' => route('participants.lobby.snapshot', $event),
                'realtime' => [...config('trivia.reverb_public'), 'channel' => 'events.'.$event->id.'.participants'],
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        });
    }

    public function snapshot(Request $request, TriviaEvent $event, ParticipantLobby $lobby): JsonResponse|RedirectResponse
    {
        // Polling must not acquire an exclusive event-row lock.
        return DB::transaction(function () use ($request, $event, $lobby): JsonResponse|RedirectResponse {
            $event = TriviaEvent::query()->findOrFail($event->id);
            $snapshot = $lobby->snapshot($request->user(), $event, ViewerTime::zone($request));

            // Background reads must not consume form errors or notices intended for
            // the next page. Also recover browsers sent here by older cached clients.
            $request->session()->reflash();
            $response = $request->expectsJson()
                ? response()->json($snapshot)
                : redirect()->route('participants.lobby', $event);

            return $response->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        });
    }

    public function checkIn(Request $request, TriviaEvent $event, ParticipantCheckIn $checkIn): RedirectResponse
    {
        $input = $request->validate([
            'registration_id' => ['required', 'uuid'],
            'expected_team_id' => ['present', 'nullable', 'uuid'],
            'confirm_check_in' => ['accepted'],
        ]);
        $checkIn->checkIn($request->user(), $event, $input['registration_id'], $input['expected_team_id']);

        return redirect()->route('participants.lobby', $event)->with('status', 'You are checked in.');
    }
}
