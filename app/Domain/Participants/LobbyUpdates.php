<?php

namespace App\Domain\Participants;

use App\Events\ParticipantLobbyChanged;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LobbyUpdates
{
    public static function notify(TriviaEvent $event): void
    {
        $eventId = $event->id;
        DB::afterCommit(function () use ($eventId): void {
            try {
                ParticipantLobbyChanged::dispatch($eventId);
            } catch (Throwable $exception) {
                // The committed change remains successful. Periodic HTTP refresh recovers
                // even when the queue or WebSocket transport is temporarily unavailable.
                report($exception);
            }
        });
    }
}
