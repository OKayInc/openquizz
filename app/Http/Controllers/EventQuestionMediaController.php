<?php

namespace App\Http\Controllers;

use App\Domain\Gameplay\PlayRules;
use App\Domain\Questions\ManageQuestions;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EventQuestionMediaController extends Controller
{
    public function prompt(Request $request, TriviaEvent $event, string $question, string $image): StreamedResponse
    {
        PlayRules::authorizeHost($request->user(), $event);
        $image = $event->questions()->findOrFail($question)->images()->findOrFail($image);

        return QuestionMedia::response($image->path, $image->mime);
    }

    public function option(Request $request, TriviaEvent $event, string $question, string $option): StreamedResponse
    {
        PlayRules::authorizeHost($request->user(), $event);
        $option = $event->questions()->findOrFail($question)->options()->findOrFail($option);
        abort_if($option->image_path === null, 404);

        return QuestionMedia::response($option->image_path, $option->image_mime);
    }

    public function move(Request $request, TriviaEvent $event, string $question, string $image, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate(['direction' => ['required', 'in:up,down']]);
        $manager->moveImage($request->user(), $event, $question, $image, $input['direction']);

        return redirect()->route('events.questions.edit', [$event, $question])->with('status', 'Image order updated.');
    }

    public function destroy(Request $request, TriviaEvent $event, string $question, string $image, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->deleteImage($request->user(), $event, $question, $image);

        return redirect()->route('events.questions.edit', [$event, $question])->with('status', 'Question image removed.');
    }
}
