<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Questions\ManageQuestions;
use App\Models\TriviaEvent;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EventQuestionController extends Controller
{
    public const PAGE_SIZE = 30;

    public function index(Request $request, TriviaEvent $event): View
    {
        PlayRules::authorizeHost($request->user(), $event);

        $user = $request->user();
        $targets = $user->is_system_owner ? TriviaEvent::query() : $user->hostedEvents();

        return view('events.questions.index', [
            'copyTargets' => $targets->where('trivia_events.state', EventState::Draft->value)
                ->orderBy('trivia_events.name')->orderBy('trivia_events.id')
                ->get(['trivia_events.id', 'trivia_events.name']),
            'event' => $event,
            'questions' => $event->questions()->with('category')->withCount('images')->orderBy('position')->paginate(self::PAGE_SIZE),
            'categories' => $event->questionCategories()->withCount('questions')->orderBy('name')->get(),
        ]);
    }

    public function create(TriviaEvent $event): View
    {
        Gate::authorize('manage', $event);
        abort_unless($event->state === EventState::Draft, 422);

        return view('events.questions.form', [
            'event' => $event,
            'question' => null,
            'categories' => $event->questionCategories()->orderBy('name')->get(),
        ]);
    }

    public function edit(TriviaEvent $event, string $question): View
    {
        Gate::authorize('manage', $event);
        abort_unless($event->state === EventState::Draft, 422);

        return view('events.questions.form', [
            'event' => $event,
            'question' => $event->questions()->with(['options', 'images'])->findOrFail($question),
            'categories' => $event->questionCategories()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, TriviaEvent $event, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->save($request->user(), $event, null, $request->all());

        return redirect()->route('events.questions.index', $event)->with('status', 'Question created.');
    }

    public function update(Request $request, TriviaEvent $event, string $question, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->save($request->user(), $event, $question, $request->all());

        return redirect()->route('events.questions.index', $event)->with('status', 'Question saved.');
    }

    public function destroy(Request $request, TriviaEvent $event, string $question, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->delete($request->user(), $event, $question);

        return redirect()->route('events.questions.index', $event)->with('status', 'Question deleted.');
    }
}
