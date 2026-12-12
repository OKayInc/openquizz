<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Events\ManageHosts;
use App\Domain\Identity\InvitationRecipients;
use App\Domain\Participants\ContestantEligibility;
use App\Domain\Participants\ParticipantCheckIn;
use App\Models\EventDeregistration;
use App\Models\HostInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Notifications\HostInvited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

class EventHostController extends Controller
{
    public function dashboard(Request $request): Response
    {
        $user = $request->user();
        $events = $user->is_system_owner ? TriviaEvent::query() : $user->hostedEvents();
        $invitations = HostInvitation::where('email', $user->email)->where('status', 'pending')->where('expires_at', '>', now())->with('event')->latest()->get();

        $registeredEvents = TriviaEvent::query()
            ->where('state', '!=', EventState::Draft->value)
            ->whereRelation('registrations', 'user_id', $user->id)
            ->orderBy('name')->orderBy('id')
            ->paginate(20, ['id', 'name', 'state'], 'registrations_page')->fragment('my-registrations');
        $paidDeregistrations = EventDeregistration::query()
            ->where('user_id', $user->id)->where('refund_status', '!=', 'not_applicable')
            ->with('event:id,name')->latest()->orderByDesc('id')
            ->paginate(20, ['id', 'trivia_event_id', 'refund_status', 'refund_basis_points', 'created_at'], 'deregistrations_page')
            ->fragment('paid-deregistrations');

        return response()->view('events.dashboard', [
            'events' => $events->latest('trivia_events.created_at')->paginate(20),
            'invitations' => $invitations,
            'registeredEvents' => $registeredEvents,
            'paidDeregistrations' => $paidDeregistrations,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, ManageHosts $hosts): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $event = $hosts->create($request->user(), $input['name']);

        return redirect()->route('events.show', $event)->with('status', 'Draft event created.');
    }

    public function show(TriviaEvent $event): Response
    {
        Gate::authorize('manage', $event);

        $registrations = $event->registrations()
            ->join('users', 'users.id', '=', 'event_registrations.user_id')
            ->leftJoin('event_teams', 'event_teams.id', '=', 'event_registrations.event_team_id')
            ->leftJoinSub(ContestantEligibility::conflictingUsers($event)->select('users.id'), 'ineligible_users', 'ineligible_users.id', '=', 'event_registrations.user_id')
            ->orderBy('users.name')->orderBy('event_registrations.id')
            ->paginate(20, [
                'event_registrations.id', 'event_registrations.created_at',
                'event_registrations.event_team_id', 'event_registrations.checked_in_at',
                'event_teams.name as team_name', 'event_teams.captain_user_id', 'event_registrations.user_id',
                'users.name as participant_name', 'ineligible_users.id as conflicting_user_id',
            ], 'participants_page')
            ->fragment('participants');
        $paidDeregistrations = EventDeregistration::query()
            ->where('trivia_event_id', $event->id)->where('refund_status', '!=', 'not_applicable')
            ->with('user:id,name')->latest()->orderByDesc('id')
            ->paginate(20, ['id', 'user_id', 'refund_status', 'refund_basis_points', 'created_at'], 'deregistrations_page')
            ->fragment('paid-deregistrations');

        return response()->view('events.show', [
            'event' => $event->load('hosts', 'invitations'),
            'participantInvitations' => $event->participantInvitations()->latest()->orderByDesc('id')
                ->paginate(20, ['id', 'email', 'status', 'expires_at'], 'participant_invitations_page')->fragment('participant-invitations'),
            'refundAsOf' => now()->toImmutable(),
            'registrations' => $registrations,
            'teams' => $event->teams()->withCount('registrations')->orderBy('name')->orderBy('id')->get(),
            'betweenQuestions' => ParticipantCheckIn::betweenQuestions($event),
            'checkInCount' => $event->registrations()->whereNotNull('checked_in_at')->count(),
            'paidDeregistrations' => $paidDeregistrations,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, TriviaEvent $event, ManageHosts $hosts): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $hosts->rename($request->user(), $event, $input['name']);

        return back()->with('status', 'Event updated.');
    }

    public function invite(Request $request, TriviaEvent $event, ManageHosts $hosts): RedirectResponse
    {
        Gate::authorize('inviteHost', $event);
        $addresses = InvitationRecipients::parse($request->input('email'));
        $results = [];
        $errors = [];
        $retry = [];
        $queued = 0;
        foreach ($addresses as $email) {
            try {
                $invitation = $hosts->invite($request->user(), $event, $email);
            } catch (ValidationException $exception) {
                $errors[] = $email.' — '.implode(' ', $exception->validator->errors()->all());
                $results[] = ['email' => $email, 'status' => 'Could not invite'];
                $retry[] = $email;

                continue;
            }

            try {
                Notification::route('mail', $invitation->email)->notify(
                    new HostInvited($event->name, $invitation->id, $invitation->expires_at->getTimestamp())
                );
                $queued++;
                $results[] = ['email' => $email, 'status' => 'Queued'];
            } catch (Throwable $exception) {
                report($exception);
                $errors[] = $email.' — The invitation email could not be queued. Try this address again.';
                $results[] = ['email' => $email, 'status' => 'Could not queue email'];
                $retry[] = $email;
            }
        }

        $response = redirect()->to(route('events.show', $event).'#invitation-results')
            ->with('status', trans_choice('{0} No invitation emails queued.|{1} One invitation email queued.|[2,*] :count invitation emails queued.', $queued, ['count' => $queued]))
            ->with('invitation_results', $results)
            ->withInput(['email' => implode("\n", $retry), 'invitation_kind' => 'host']);
        if ($errors !== []) {
            $response->withErrors(['email' => $errors]);
        }

        return $response;
    }

    public function accept(Request $request, HostInvitation $invitation, ManageHosts $hosts): RedirectResponse
    {
        $hosts->respond($request->user(), $invitation, true);

        return redirect()->route('events.show', $invitation->trivia_event_id)->with('status', 'Invitation accepted.');
    }

    public function decline(Request $request, HostInvitation $invitation, ManageHosts $hosts): RedirectResponse
    {
        $hosts->respond($request->user(), $invitation, false);

        return redirect()->route('dashboard')->with('status', 'Invitation declined.');
    }

    public function cancel(Request $request, TriviaEvent $event, HostInvitation $invitation, ManageHosts $hosts): RedirectResponse
    {
        $hosts->cancel($request->user(), $event, $invitation);

        return back()->with('status', 'Invitation cancelled.');
    }

    public function remove(Request $request, TriviaEvent $event, User $host, ManageHosts $hosts): RedirectResponse
    {
        $hosts->remove($request->user(), $event, $host);

        return redirect()->route('dashboard')->with('status', 'Host removed from this event.');
    }
}
