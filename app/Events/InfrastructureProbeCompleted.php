<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Only a random identifier and server time are public. Never put game data here. */
class InfrastructureProbeCompleted implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public readonly string $probeId, public readonly string $processedAt) {}

    public function broadcastOn(): array
    {
        return [new Channel('diagnostics.'.$this->probeId)];
    }

    public function broadcastAs(): string
    {
        return 'infrastructure.probe.completed';
    }

    public function broadcastWith(): array
    {
        return ['probe_id' => $this->probeId, 'processed_at' => $this->processedAt];
    }
}
