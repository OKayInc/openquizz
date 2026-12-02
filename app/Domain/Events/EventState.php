<?php

namespace App\Domain\Events;

use App\Domain\Shared\InvalidTransition;

enum EventState: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Paused = 'paused';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function transitionTo(self $next): self
    {
        $allowed = match ($this) {
            self::Draft => [self::Scheduled, self::Cancelled],
            self::Scheduled => [self::Draft, self::Live, self::Cancelled],
            self::Live => [self::Paused, self::Completed, self::Cancelled],
            self::Paused => [self::Live, self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
        if (! in_array($next, $allowed, true)) {
            throw new InvalidTransition("Event cannot move from {$this->value} to {$next->value}.");
        }

        return $next;
    }
}
