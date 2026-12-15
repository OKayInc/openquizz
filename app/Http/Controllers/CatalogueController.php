<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Domain\Scoring\CatalogueStatistics;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CatalogueController extends Controller
{
    public function index(Request $request, CatalogueStatistics $statistics): Response
    {
        $actor = $request->user();
        abort_unless(QuestionCatalogue::canBrowse($actor), 403);
        $destinationEvent = $this->destinationEvent($request);
        $filters = $request->validate([
            'scope' => ['sometimes', 'in:mine,global,review'],
            'q' => ['nullable', 'string', 'max:120'],
            'access' => ['nullable', 'in:free,paid'],
            'difficulty' => ['nullable', 'in:easy,medium,hard'],
            'category' => ['nullable', 'string', 'max:120'],
            'subcategory' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:35'],
            'status' => ['nullable', 'in:active,all,private,pending,published,rejected,retired'],
        ]);
        $scope = $filters['scope'] ?? 'mine';
        $playing = QuestionCatalogue::playing($actor);
        abort_if($scope !== 'mine' && $playing, 403);
        abort_if($scope === 'review' && ! $actor->is_system_owner, 403);
        $list = match ($scope) {
            'mine' => QuestionCatalogue::latestOwned($actor),
            'review' => CatalogueVersion::query()->where('status', 'pending'),
            'global' => CatalogueVersion::query()->where('status', 'published'),
        };
        if (isset($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $list->where(fn ($q) => $q->whereLike('prompt', $term)->orWhereLike('tags', $term)
                ->orWhereLike('category', $term)->orWhereLike('subcategory', $term));
        }
        if (isset($filters['category'])) {
            $list->whereLike('category', $filters['category']);
        }
        if (isset($filters['access'])) {
            $list->where('access', $filters['access']);
        }
        if (isset($filters['difficulty'])) {
            $list->where('difficulty', $filters['difficulty']);
        }
        foreach (['subcategory', 'language'] as $field) {
            if (isset($filters[$field])) {
                $list->whereLike($field, $filters[$field]);
            }
        }
        if ($scope === 'mine') {
            $filters['status'] ??= 'active';
            if ($filters['status'] === 'active') {
                $list->where('status', '!=', 'retired');
            } elseif ($filters['status'] !== 'all') {
                $list->where('status', $filters['status']);
            }
        }
        $versions = $list->with('item')->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(20, ['id', 'catalogue_item_id', 'revision', 'prompt', 'answer_type', 'category', 'subcategory', 'language', 'access', 'status', 'tags', 'difficulty'])
            ->withQueryString();
        $visible = $versions->getCollection()->reject(fn ($version) => QuestionCatalogue::locked($actor, $version));

        return response()->view('catalogue.index', [
            'versions' => $versions,
            'scope' => $scope,
            'playing' => $playing,
            'filters' => $filters,
            'destinationEvent' => $destinationEvent,
            'selectionParameters' => $destinationEvent ? ['destination_event_id' => $destinationEvent->id] : [],
            'summaries' => $statistics->forList($visible),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, CatalogueVersion $version, CatalogueStatistics $statistics): Response
    {
        $actor = $request->user();
        QuestionCatalogue::authorizeView($actor, $version);
        $destinationEvent = $this->destinationEvent($request);
        $mine = $actor->id === $version->item->owner_id;
        $locked = QuestionCatalogue::locked($actor, $version);
        $drafts = $actor->is_system_owner ? TriviaEvent::query() : $actor->hostedEvents();
        $importable = $version->status !== 'retired' && $version->access === 'free' && ($version->status === 'published' || $mine);
        $history = $mine ? $version->item->versions()->orderByDesc('revision')->get(['id', 'revision', 'status']) : collect();
        $latest = $history->first();

        return response()->view('catalogue.show', [
            'version' => $version,
            'mine' => $mine,
            'locked' => $locked,
            'admin' => $actor->is_system_owner && ! QuestionCatalogue::playing($actor),
            'history' => $history,
            'latest' => $latest,
            'editable' => $mine && $latest?->id === $version->id && $version->status !== 'pending',
            'duplicable' => ! $locked && ($mine || ($version->access === 'free' && $version->status === 'published')),
            'importable' => $importable,
            'destinationEvent' => $destinationEvent,
            'selectionParameters' => $destinationEvent ? ['destination_event_id' => $destinationEvent->id] : [],
            'targets' => $importable && ! $destinationEvent ? $drafts->where('trivia_events.state', EventState::Draft->value)
                ->orderBy('trivia_events.name')->get(['trivia_events.id', 'trivia_events.name']) : collect(),
            'statistics' => $locked ? null : $statistics->forVersion($version),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function media(Request $request, CatalogueVersion $version, string $image): StreamedResponse
    {
        QuestionCatalogue::authorizeView($request->user(), $version);
        abort_if(QuestionCatalogue::locked($request->user(), $version), 403);
        $file = $version->media()->findOrFail($image);

        return QuestionMedia::response($file->path, $file->mime);
    }

    public function create(Request $request, TriviaEvent $event, string $question): Response
    {
        PlayRules::authorizeHost($request->user(), $event);
        $source = $event->questions()->with(['images', 'options', 'category'])->findOrFail($question);

        return response()->view('catalogue.create', [
            'event' => $event,
            'question' => $source,
            'fingerprint' => CatalogueSnapshot::fingerprint($source),
            'previous' => QuestionCatalogue::latestOwned($request->user())->where('status', '!=', 'pending')
                ->orderByDesc('updated_at')->get(['id', 'prompt', 'revision']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TriviaEvent $event, string $question, QuestionCatalogue $catalogue): RedirectResponse
    {
        PlayRules::authorizeHost($request->user(), $event);
        $version = $catalogue->save($request->user(), $event, $question, $request->all());

        return redirect()->route('catalogue.show', $version)->with('status', $version->wasRecentlyCreated
            ? 'Saved privately in your catalogue.' : 'This question was already saved.');
    }

    public function import(Request $request, CatalogueVersion $version, QuestionCatalogue $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'destination_event_id' => ['required', 'uuid'],
            'return_to_event' => ['sometimes', 'boolean'],
        ]);
        $question = $catalogue->import($request->user(), $version, $data['destination_event_id']);

        if ($data['return_to_event'] ?? false) {
            return redirect()->route('events.questions.index', $question->trivia_event_id)
                ->with('status', 'Included from the catalogue. Edits here affect this event only.');
        }

        return redirect()->route('events.questions.edit', [$question->trivia_event_id, $question])
            ->with('status', 'Added to your draft. Edits here affect this event only.');
    }

    public function moderate(Request $request, CatalogueVersion $version, QuestionCatalogue $catalogue): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:submit,approve,reject,withdraw']]);
        $catalogue->moderate($request->user(), $version, $data['action']);

        if ($data['action'] === 'withdraw' && $request->user()->id === $version->item->owner_id) {
            return redirect()->route('catalogue.show', $version)
                ->with('status', 'Version withdrawn. You can save a new private revision from this preview.');
        }

        return redirect()->route('catalogue.index')->with('status', 'Catalogue status updated.');
    }

    private function destinationEvent(Request $request): ?TriviaEvent
    {
        $data = $request->validate(['destination_event_id' => ['nullable', 'uuid']]);
        $eventId = $data['destination_event_id'] ?? null;
        if ($eventId === null) {
            return null;
        }

        $event = TriviaEvent::query()->findOrFail($eventId);
        Gate::forUser($request->user())->authorize('manage', $event);
        abort_unless($event->state === EventState::Draft, 422, 'Choose a draft event to include catalogue questions.');

        return $event;
    }
}
