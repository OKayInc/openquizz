<?php

namespace App\Http\Controllers;

use App\Domain\Participants\ManageTeams;
use App\Models\EventTeam;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EventTeamController extends Controller
{
    public function store(Request $request, TriviaEvent $event, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $teams->create($request->user(), $event, $input['name']);

        return $this->done($event, 'Team created.');
    }

    public function captain(Request $request, TriviaEvent $event, EventTeam $team, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['registration_id' => ['required', 'uuid']]);
        $teams->appointCaptain($request->user(), $event, $team, $input['registration_id']);

        return redirect()->to(route('events.show', $event).'#participants')->with('status', 'Team captain updated.');
    }

    public function update(Request $request, TriviaEvent $event, EventTeam $team, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $teams->rename($request->user(), $event, $team, $input['name']);

        return $this->done($event, 'Team name updated.');
    }

    public function destroy(Request $request, TriviaEvent $event, EventTeam $team, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $request->validate(['confirm_disband' => ['accepted']]);
        $teams->disband($request->user(), $event, $team);

        return $this->done($event, 'Team disbanded. Its members remain registered and can join another team.');
    }

    public function rotate(Request $request, TriviaEvent $event, EventTeam $team, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $request->validate(['confirm_rotate' => ['accepted']]);
        $teams->rotateLink($request->user(), $event, $team);

        return $this->done($event, 'Team invitation link replaced.');
    }

    public function assign(Request $request, TriviaEvent $event, string $registration, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['team_id' => ['present', 'nullable', 'uuid']]);
        $teams->assign($request->user(), $event, $registration, $input['team_id'] ?? null);

        return redirect()->to(route('events.show', $event).'#participants')->with('status', 'Team membership updated. Check in again after changing teams.');
    }

    public function createAndAssign(Request $request, TriviaEvent $event, string $registration, ManageTeams $teams): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $parameters = ['event' => $event];
        $page = filter_var($request->input('participants_page'), FILTER_VALIDATE_INT);
        if ($page > 1) {
            $parameters['participants_page'] = $page;
        }
        $roster = route('events.show', $parameters).'#participants';

        try {
            $input = $request->validate(['name' => ['required', 'string', 'max:100']]);
            $teams->createAndAssign($request->user(), $event, $registration, $input['name']);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('createTeamFor-'.$registration)->redirectTo($roster);
        }

        return redirect()->to($roster)->with('status', 'Team created and participant assigned.');
    }

    private function done(TriviaEvent $event, string $message): RedirectResponse
    {
        return redirect()->to(route('events.show', $event).'#teams')->with('status', $message);
    }
}
