<?php

namespace App\Http\Controllers;

use App\Domain\Questions\ReuseQuestions;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EventQuestionReuseController extends Controller
{
    public function copy(Request $request, TriviaEvent $event, ReuseQuestions $reuse): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $destination = $reuse->copy($request->user(), $event, $request->only(['destination_event_id', 'question_ids']));
        $page = max(1, (int) ceil($destination->questions()->count() / EventQuestionController::PAGE_SIZE));
        $count = count($request->input('question_ids'));

        return redirect()->route('events.questions.index', $page > 1 ? [$destination, 'page' => $page] : [$destination])
            ->with('status', $count.' question(s) copied.');
    }

    public function move(Request $request, TriviaEvent $event, string $question, ReuseQuestions $reuse): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $position = $reuse->move($request->user(), $event, $question, $request->only(['direction', 'position']));
        $page = intdiv($position - 1, EventQuestionController::PAGE_SIZE) + 1;

        return redirect()->route('events.questions.index', $page > 1 ? [$event, 'page' => $page] : [$event])
            ->with('status', 'Question order updated.');
    }
}
