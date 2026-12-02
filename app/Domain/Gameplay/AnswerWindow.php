<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AnswerWindow
{
    public function __construct(public DateTimeImmutable $opensAt, public DateTimeImmutable $deadlineAt)
    {
        if ($deadlineAt <= $opensAt) {
            throw new InvalidArgumentException('The answer deadline must be after the opening time.');
        }
    }

    public function accepts(EventState $event, QuestionState $question, DateTimeImmutable $serverNow): bool
    {
        return $event === EventState::Live
            && $question === QuestionState::Open
            && $serverNow >= $this->opensAt
            && $serverNow < $this->deadlineAt;
    }
}
