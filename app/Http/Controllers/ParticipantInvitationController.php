<?php

namespace App\Http\Controllers;

use App\Domain\Identity\AccountRules;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Notifications\ParticipantInvited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class ParticipantInvitationController extends Controller
{
    public function store(Request $request, TriviaEvent $event, ManageParticipantInvitations $invitations): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $invitation = $invitations->issue($request->user(), $event, AccountRules::email($data['email']));
        $back = redirect()->to(route('events.show', $event).'#participant-invitations');

        if (! $invitation->wasRecentlyCreated) {
            return $back->with('status', 'This email address already has a pending participant invitation.');
        }

        try {
            Notification::route('mail', $invitation->email)->notify(new ParticipantInvited($event->name, $invitation->reviewUrl()));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return $back->withErrors(['email' => 'The invitation was saved, but the email could not be sent. Revoke it and send a new invitation to retry.']);
        }

        return $back->with('status', 'Participant invitation sent.');
    }

    public function destroy(Request $request, TriviaEvent $event, ParticipantInvitation $invitation, ManageParticipantInvitations $invitations): RedirectResponse
    {
        $invitations->revoke($request->user(), $event, $invitation);

        return redirect()->to(route('events.show', $event).'#participant-invitations')->with('status', 'Participant invitation revoked.');
    }

    public function show(Request $request, ParticipantInvitation $invitation, ManageParticipantInvitations $invitations): Response
    {
        $event = $invitations->review($request->user(), $invitation);

        return response()->view('participants.invitation', ['event' => $event, 'invitation' => $invitation])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, ParticipantInvitation $invitation, ManageParticipantInvitations $invitations): RedirectResponse
    {
        $data = $request->validate(['password' => ['nullable', 'string', 'max:72']]);
        $invitations->accept($request->user(), $invitation, $data['password'] ?? null);

        return redirect()->route('participants.form', $invitation->trivia_event_id)->with('status', 'You are registered for this event.');
    }
}
