<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventReadiness;
use App\Domain\Events\PublishEvent;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Questions\AudienceQuestion;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EventPublicationController extends Controller
{
    public function review(TriviaEvent $event, EventReadiness $readiness): Response
    {
        Gate::authorize('manage', $event);

        return response()->view('events.publication', [
            'event' => $event,
            'review' => $readiness->inspect($event),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, TriviaEvent $event): Response
    {
        PlayRules::authorizeHost($request->user(), $event);
        // Do not even select exact answers or correctness flags for this page.
        $questions = $event->questions()->orderBy('position')->with([
            'images:id,trivia_question_id,position',
            'options:id,trivia_question_id,label,image_path,position',
        ])->paginate(1, ['id', 'trivia_event_id', 'prompt', 'answer_type', 'time_limit_seconds', 'position']);
        $question = $questions->first();
        abort_if($question === null && $questions->currentPage() > 1, 404);

        return response()->view('events.preview', [
            'eventName' => $event->name,
            'reviewUrl' => route('events.publication.review', $event),
            'preview' => $question === null ? null : AudienceQuestion::preview($event, $question),
            'number' => $questions->currentPage(),
            'total' => $questions->total(),
            'previousUrl' => $questions->previousPageUrl(),
            'nextUrl' => $questions->nextPageUrl(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function change(Request $request, TriviaEvent $event, PublishEvent $publication): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate([
            'action' => ['required', Rule::in(['publish', 'return_to_draft', 'cancel'])],
            'confirm_cancellation' => ['required_if:action,cancel', 'accepted_if:action,cancel'],
        ]);
        $publication->change($request->user(), $event, $input['action']);

        return redirect()->route('events.publication.review', $event)->with('status', match ($input['action']) {
            'publish' => 'Event published. It is ready to start in a future gameplay milestone.',
            'return_to_draft' => 'Event returned to draft. Editing is unlocked.',
            'cancel' => 'Event permanently cancelled.',
        });
    }
}
