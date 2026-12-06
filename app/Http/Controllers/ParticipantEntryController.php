<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Identity\AccountRules;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Domain\Participants\ParticipantLobby;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Participants\RegisterParticipant;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ParticipantEntryController extends Controller
{
    public function enter(Request $request, TriviaEvent $event): Response|RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }
        if ($event->registrations()->where('user_id', $request->user()->id)->exists()) {
            return redirect()->route('participants.lobby', $event);
        }
        abort_unless($event->state === EventState::Scheduled, 404);
        if (RegisterParticipant::isPubliclyAvailable($event)) {
            return redirect()->route('participants.form', $event);
        }
        $invitation = $event->participantInvitations()
            ->where('email', AccountRules::email($request->user()->email))
            ->where('status', 'pending')->where('expires_at', '>', now())
            ->with('inviter')->latest()->get()
            ->first(fn ($invitation): bool => $invitation->inviter?->can('manage', $event) ?? false);
        if ($invitation !== null && ManageParticipantInvitations::supports($event)) {
            return redirect()->to($invitation->reviewUrl());
        }

        // A reusable public link does not reveal an invitation-only event's details
        // or replace a recipient's individual invitation.
        return response()->view('participants.entry')
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function team(Request $request, TriviaEvent $event, string $token, ParticipantLobby $lobby): Response|RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }
        abort_unless($event->state === EventState::Scheduled && ! $event->payment_required
            && $event->participation_mode === ParticipationMode::Team, 404);
        $team = $event->teams()->where('join_token', $token)->firstOrFail();
        $request->session()->put('pending_team.'.$event->id, $token);
        if (! $event->registrations()->where('user_id', $request->user()->id)->exists()) {
            return $this->enter($request, $event);
        }
        $registration = $lobby->registration($request->user(), $event);

        return response()->view('participants.team-join', [
            'event' => $event,
            'team' => $team,
            'registration' => $registration,
            'canJoin' => $registration->event_team_id === null || $registration->event_team_id === $team->id,
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public static function afterRegistration(Request $request, TriviaEvent $event): string
    {
        $token = $request->session()->get('pending_team.'.$event->id);
        if (is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1
            && $event->state === EventState::Scheduled && $event->participation_mode === ParticipationMode::Team
            && $event->teams()->where('join_token', $token)->exists()) {
            return route('participants.teams.link', ['event' => $event, 'token' => $token]);
        }
        $request->session()->forget('pending_team.'.$event->id);

        return route('participants.lobby', $event);
    }
}
