<?php

namespace App\Domain\Gameplay;

use App\Domain\Shared\InvalidTransition;

/** State of one live question instance, not the reusable question-bank record. */
enum QuestionState: string
{
    case Pending = 'pending';
    case Open = 'open';
    case Closed = 'closed';
    case Revealed = 'revealed';
    case Voided = 'voided';

    public function transitionTo(self $next): self
    {
        $allowed = match ($this) {
            self::Pending => [self::Open, self::Voided],
            self::Open => [self::Closed, self::Voided],
            self::Closed => [self::Revealed, self::Voided],
            self::Revealed, self::Voided => [],
        };
        if (! in_array($next, $allowed, true)) {
            throw new InvalidTransition("Question cannot move from {$this->value} to {$next->value}.");
        }

        return $next;
    }
}
