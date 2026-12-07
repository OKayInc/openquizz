<?php

namespace App\Http\Controllers;

use App\Domain\Gameplay\LiveGame;
use App\Domain\Participants\ParticipantLobby;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LiveGameController extends Controller
{
    public function show(Request $request, TriviaEvent $event, LiveGame $game): Response
    {
        $isHost = $request->user()->can('manage', $event);
        abort_unless($isHost || ParticipantLobby::canView($request->user(), $event), 403);
        $snapshot = $game->snapshot($event, $isHost);

        return response()->view('gameplay.show', [
            'event' => $event,
            'isHost' => $isHost,
            'snapshot' => $snapshot,
            'stateUrl' => route('game.state', $event),
            'commandUrl' => $isHost ? route('game.command', $event) : null,
            'realtime' => [...config('trivia.reverb_public'),
                'channel' => 'events.'.$event->id.'.'.($isHost ? 'hosts' : 'participants')],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function state(Request $request, TriviaEvent $event, LiveGame $game): JsonResponse
    {
        $isHost = $request->user()->can('manage', $event);
        abort_unless($isHost || ParticipantLobby::canView($request->user(), $event), 403);
        // A fresh read with no exclusive event lock; safe during concurrent host writes.
        $data = DB::transaction(fn (): array => $game->snapshot(TriviaEvent::findOrFail($event->id), $isHost));

        return response()->json($data)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function command(Request $request, TriviaEvent $event, LiveGame $game): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage', $event);
        $input = $request->validate([
            'action' => ['required', Rule::in(['start', 'pause', 'resume', 'open', 'close', 'reveal', 'void', 'complete', 'cancel'])],
            'round_id' => ['nullable', 'uuid'],
        ]);
        $game->command($request->user(), $event, $input['action'], $input['round_id'] ?? null);

        return $request->expectsJson()
            ? response()->json(['ok' => true])
            : redirect()->route('game.show', $event)->with('status', 'Game updated.');
    }

    public function media(Request $request, TriviaEvent $event, string $round, string $kind, string $asset): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403);
        abort_unless($request->user()->can('manage', $event)
            || ParticipantLobby::canView($request->user(), $event), 403);
        abort_unless(in_array($kind, ['prompt', 'option'], true), 404);
        $live = $event->liveRounds()->findOrFail($round);
        abort_unless($live->state->value !== 'pending' && $live->state->value !== 'voided', 404);
        $snapshot = $live->question_snapshot;
        if ($kind === 'prompt') {
            abort_unless(in_array($asset, $snapshot['images'], true), 404);
            $image = $event->questions()->findOrFail($live->trivia_question_id)->images()->findOrFail($asset);

            return QuestionMedia::response($image->path, $image->mime);
        }
        $option = collect($snapshot['options'])->firstWhere('id', $asset);
        abort_unless($option !== null && $option['has_image'], 404);
        $image = $event->questions()->findOrFail($live->trivia_question_id)->options()->findOrFail($asset);

        return QuestionMedia::response($image->image_path, $image->image_mime);
    }
}
