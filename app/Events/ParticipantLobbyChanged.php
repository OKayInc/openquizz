<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** An invalidation only: every recipient must fetch an authorized fresh snapshot. */
class ParticipantLobbyChanged implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 3;

    public int $timeout = 15;

    public function __construct(public readonly string $eventId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('events.'.$this->eventId.'.participants')];
    }

    public function broadcastAs(): string
    {
        return 'participant.lobby.changed';
    }

    public function broadcastWith(): array
    {
        return ['event_id' => $this->eventId];
    }
}
