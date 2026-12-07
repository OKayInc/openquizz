<?php

namespace App\Jobs;

use App\Domain\Gameplay\LiveGame;
use App\Models\TriviaEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExpireLiveRound implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $eventId, public readonly string $roundId) {}

    public function handle(LiveGame $game): void
    {
        $event = TriviaEvent::find($this->eventId);
        if ($event) {
            $game->expire($event, $this->roundId);
        }
    }
}
