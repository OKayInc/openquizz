<?php

namespace App\Http\Controllers;

use App\Domain\Gameplay\LiveGame;
use App\Domain\Gameplay\PlayRules;
use App\Domain\Gameplay\PlayService;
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
        $isHost = PlayRules::isHost($request->user(), $event);
        abort_unless($isHost || ParticipantLobby::canView($request->user(), $event), 403);
        $display = $isHost && $request->boolean('display');
        $snapshot = DB::transaction(fn (): array => $game->snapshot($event->fresh(), $isHost && ! $display, $isHost ? null : $request->user()));

        return response()->view('gameplay.show', [
            'event' => $event,
            'isHost' => $isHost,
            'snapshot' => $snapshot,
            'stateUrl' => route('game.state', $display ? [$event, 'display' => 1] : $event),
            'playUrl' => $display ? null : route('game.play', $event),
            'commandUrl' => $isHost && ! $display ? route('game.command', $event) : null,
            'realtime' => [...config('trivia.reverb_public'),
                'personal' => $isHost ? null : 'users.'.$request->user()->id,
                'channel' => 'events.'.$event->id.'.'.($isHost ? 'hosts' : 'participants')],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function state(Request $request, TriviaEvent $event, LiveGame $game): JsonResponse
    {
        $isHost = PlayRules::isHost($request->user(), $event);
        abort_unless($isHost || ParticipantLobby::canView($request->user(), $event), 403);
        // A fresh read with no exclusive event lock; safe during concurrent host writes.
        $data = DB::transaction(fn (): array => $game->snapshot(TriviaEvent::findOrFail($event->id), $isHost && ! $request->boolean('display'), $isHost ? null : $request->user()));

        return response()->json($data)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function play(Request $request, TriviaEvent $event, PlayService $service): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['buzz', 'submit', 'suggest', 'grant', 'spoken', 'judge', 'correct', 'reserve'])],
            'request_id' => ['required', 'uuid'],
            'round_id' => ['required_unless:action,reserve', 'uuid'],
            'attempt_id' => ['required_if:action,grant,spoken,judge,correct', 'uuid'],
            'answer' => ['required_if:action,submit,suggest,reserve', 'string', 'max:2000'],
            'prompt' => ['required_if:action,reserve', 'string', 'max:2000'],
            'correct' => ['required_if:action,correct', 'boolean'],
            'reason' => ['required_if:action,correct', 'string', 'max:500'],
        ]);
        $service->act($request->user(), $event, $input);

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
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
