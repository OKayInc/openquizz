<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Invalidation only: no secret game state is broadcast. */
class GameStateChanged implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 3;

    public function __construct(public readonly string $eventId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('events.'.$this->eventId.'.hosts'),
            new PrivateChannel('events.'.$this->eventId.'.participants')];
    }

    public function broadcastAs(): string
    {
        return 'game.changed';
    }

    public function broadcastWith(): array
    {
        return ['event_id' => $this->eventId];
    }
}
