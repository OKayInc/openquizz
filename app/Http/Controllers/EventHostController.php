<?php

namespace App\Http\Controllers;

use App\Domain\Events\ManageHosts;
use App\Domain\Identity\AccountRules;
use App\Domain\Participants\ContestantEligibility;
use App\Models\HostInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Notifications\HostInvited;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

class EventHostController extends Controller
{
    public function dashboard(Request $request): View
    {
        $user = $request->user();
        $events = $user->is_system_owner ? TriviaEvent::query() : $user->hostedEvents();
        $invitations = HostInvitation::where('email', $user->email)->where('status', 'pending')->where('expires_at', '>', now())->with('event')->latest()->get();

        return view('events.dashboard', ['events' => $events->latest('trivia_events.created_at')->paginate(20), 'invitations' => $invitations]);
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
            ->leftJoinSub(ContestantEligibility::conflictingUsers($event)->select('users.id'), 'ineligible_users', 'ineligible_users.id', '=', 'event_registrations.user_id')
            ->orderBy('users.name')->orderBy('event_registrations.id')
            ->paginate(20, [
                'event_registrations.id', 'event_registrations.created_at',
                'users.name as participant_name', 'ineligible_users.id as conflicting_user_id',
            ], 'participants_page')
            ->fragment('participants');

        return response()->view('events.show', [
            'event' => $event->load('hosts', 'invitations'),
            'registrations' => $registrations,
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
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $invitation = $hosts->invite($request->user(), $event, $input['email']);
        Notification::route('mail', $invitation->email)->notify(new HostInvited($event->name));

        return back()->with('status', 'Invitation sent. The recipient must verify their email and accept it.');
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
