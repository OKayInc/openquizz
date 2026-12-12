<?php

namespace App\Http\Controllers;

use App\Domain\Scoring\ParticipantStatistics;
use App\Support\ViewerTime;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class ParticipantStatisticsController extends Controller
{
    public function index(Request $request, ParticipantStatistics $statistics): Response
    {
        $input = $request->validate([
            'scope' => ['sometimes', Rule::in(['personal', 'team'])],
            'event' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $teams = ($input['scope'] ?? 'personal') === 'team';
        $eventId = $input['event'] ?? null;
        $data = $statistics->forUser($request->user(), $teams, $eventId);
        abort_if($eventId && ! $data['events'], 404);

        $page = $eventId ? 1 : (int) ($input['page'] ?? 1);
        $data['history'] = new LengthAwarePaginator(
            array_slice($data['history'], ($page - 1) * 10, 10), $data['events'], 10, $page,
            ['path' => route('statistics.index'), 'query' => ['scope' => $teams ? 'team' : 'personal'], 'fragment' => 'history']
        );

        return response()->view('statistics.index', $data + [
            'teams' => $teams, 'eventId' => $eventId, 'timezone' => ViewerTime::zone($request),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
