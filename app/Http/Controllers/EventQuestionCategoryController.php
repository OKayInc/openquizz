<?php

namespace App\Http\Controllers;

use App\Domain\Questions\ManageQuestions;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EventQuestionCategoryController extends Controller
{
    public function store(Request $request, TriviaEvent $event, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->saveCategory($request->user(), $event, null, $request->all());

        return redirect()->route('events.questions.index', $event)->with('status', 'Category created.');
    }

    public function update(Request $request, TriviaEvent $event, string $category, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->saveCategory($request->user(), $event, $category, $request->all());

        return redirect()->route('events.questions.index', $event)->with('status', 'Category renamed.');
    }

    public function destroy(Request $request, TriviaEvent $event, string $category, ManageQuestions $manager): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $manager->deleteCategory($request->user(), $event, $category);

        return redirect()->route('events.questions.index', $event)->with('status', 'Category deleted. Its questions were kept.');
    }
}
