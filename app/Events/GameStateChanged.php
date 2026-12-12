<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Invalidation only: no secret game state is broadcast. */
class GameStateChanged implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 3;

    public function __construct(public readonly string $eventId, private readonly ?array $recipients = null) {}

    /** Scope entry notifications to the console and affected players. A host
     * transition invalidates every view. Payloads are always event IDs only.
     */
    public static function afterWrite(string $eventId, ?array $recipients = null): void
    {
        DB::afterCommit(static function () use ($eventId, $recipients): void {
            try {
                self::dispatch($eventId, $recipients);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('events.'.$this->eventId.'.hosts')];
        if ($this->recipients === null) {
            $channels[] = new PrivateChannel('events.'.$this->eventId.'.participants');
        } else {
            foreach ($this->recipients as $userId) {
                $channels[] = new PrivateChannel('users.'.$userId);
            }
        }

        return $channels;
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
