<?php

namespace App\Domain\Participants;

use App\Domain\Events\EventState;
use App\Events\GameStateChanged;
use App\Events\ParticipantLobbyChanged;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LobbyUpdates
{
    public static function notify(TriviaEvent $event, bool $refreshGame = false): void
    {
        $eventId = $event->id;
        $notifyPlayers = $refreshGame && in_array($event->state, [EventState::Live, EventState::Paused], true);
        DB::afterCommit(function () use ($eventId, $notifyPlayers): void {
            try {
                ParticipantLobbyChanged::dispatch($eventId);
                if ($notifyPlayers) {
                    GameStateChanged::dispatch($eventId);
                }
            } catch (Throwable $exception) {
                // The committed change remains successful. Periodic HTTP refresh recovers
                // even when the queue or WebSocket transport is temporarily unavailable.
                report($exception);
            }
        });
    }
}
