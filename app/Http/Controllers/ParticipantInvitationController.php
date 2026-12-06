<?php

namespace App\Http\Controllers;

use App\Domain\Identity\InvitationRecipients;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Notifications\ParticipantInvited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

class ParticipantInvitationController extends Controller
{
    public function store(Request $request, TriviaEvent $event, ManageParticipantInvitations $invitations): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $addresses = InvitationRecipients::parse($request->input('email'));
        $results = [];
        $errors = [];
        $retry = [];
        $queued = 0;
        foreach ($addresses as $email) {
            try {
                $invitation = $invitations->issue($request->user(), $event, $email);
            } catch (ValidationException $exception) {
                $errors[] = $email.' — '.implode(' ', $exception->validator->errors()->all());
                $results[] = ['email' => $email, 'status' => 'Could not invite'];
                $retry[] = $email;

                continue;
            }

            if (! $invitation->wasRecentlyCreated) {
                $results[] = ['email' => $email, 'status' => 'Already pending'];

                continue;
            }
            try {
                Notification::route('mail', $invitation->email)->notify(
                    new ParticipantInvited($event->name, $invitation->reviewUrl(), $invitation->id, $invitation->expires_at->getTimestamp())
                );
                $queued++;
                $results[] = ['email' => $email, 'status' => 'Queued'];
            } catch (Throwable $exception) {
                report($exception);
                try {
                    $invitations->revoke($request->user(), $event, $invitation);
                } catch (ValidationException) {
                    // A concurrent acceptance or revocation already settled this invitation.
                }
                $errors[] = $email.' — The invitation email could not be queued. Try this address again.';
                $results[] = ['email' => $email, 'status' => 'Could not queue email'];
                $retry[] = $email;
            }
        }

        $response = redirect()->to(route('events.show', $event).'#invitation-results')
            ->with('status', trans_choice('{0} No invitation emails queued.|{1} One invitation email queued.|[2,*] :count invitation emails queued.', $queued, ['count' => $queued]))
            ->with('invitation_results', $results)
            ->withInput(['email' => implode("\n", $retry), 'invitation_kind' => 'participant']);
        if ($errors !== []) {
            $response->withErrors(['email' => $errors]);
        }

        return $response;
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

        return redirect()->to(ParticipantEntryController::afterRegistration($request, $invitation->event))->with('status', 'You are registered for this event.');
    }
}
