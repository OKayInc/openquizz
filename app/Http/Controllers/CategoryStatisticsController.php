<?php

namespace App\Http\Controllers;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Scoring\CatalogueStatistics;
use App\Models\TriviaEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CategoryStatisticsController extends Controller
{
    public function __construct(private readonly CatalogueStatistics $statistics) {}

    public function event(Request $request, TriviaEvent $event): Response
    {
        PlayRules::authorizeHost($request->user(), $event);
        abort_unless($event->state === EventState::Completed, 404);

        return $this->report($event);
    }

    public function system(): Response
    {
        Gate::authorize('access-system');

        return $this->report(null);
    }

    private function report(?TriviaEvent $event): Response
    {
        return response()->view('statistics.categories', [
            'event' => $event,
            'categories' => $this->statistics->byCategory($event),
        ])->header('Cache-Control', 'private, no-store');
    }
}
