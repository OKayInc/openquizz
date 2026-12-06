<?php

namespace App\Http\Controllers;

use App\Domain\Participants\ManageTeams;
use App\Models\EventTeam;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ParticipantTeamController extends Controller
{
    public function store(Request $request, TriviaEvent $event, ManageTeams $teams): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:100'], 'registration_id' => ['required', 'uuid']]);
        $teams->create($request->user(), $event, $input['name'], $input['registration_id']);
        $request->session()->forget('pending_team.'.$event->id);

        return redirect()->route('participants.lobby', $event)->with('status', 'Team created.');
    }

    public function join(Request $request, TriviaEvent $event, ManageTeams $teams): RedirectResponse
    {
        $input = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'registration_id' => ['required', 'uuid'],
        ], [
            'token.required' => 'Enter the team join code shared by a teammate.',
            'token.regex' => 'Enter the 64-character team join code. If you received an invitation link, open it in your browser instead.',
        ]);
        $teams->join($request->user(), $event, $input['token'], $input['registration_id']);
        $request->session()->forget('pending_team.'.$event->id);

        return redirect()->route('participants.lobby', $event)->with('status', 'You have joined the team.');
    }

    public function leave(Request $request, TriviaEvent $event, ManageTeams $teams): RedirectResponse
    {
        $input = $request->validate([
            'registration_id' => ['required', 'uuid'],
            'expected_team_id' => ['required', 'uuid'],
            'confirm_leave' => ['accepted'],
        ]);
        $teams->leave($request->user(), $event, $input['registration_id'], $input['expected_team_id']);

        return redirect()->route('participants.lobby', $event)->with('status', 'You have left the team. Your event registration is still active.');
    }

    public function rotate(Request $request, TriviaEvent $event, EventTeam $team, ManageTeams $teams): RedirectResponse
    {
        $request->validate(['confirm_rotate' => ['accepted']]);
        $teams->rotateLink($request->user(), $event, $team);

        return redirect()->route('participants.lobby', $event)->with('status', 'Team invitation link replaced. Share the new link with your teammates.');
    }
}
