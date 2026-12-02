<?php

namespace App\Domain\Scoring;

use InvalidArgumentException;

final readonly class ScoreRules
{
    public function __construct(public int $correctPoints, public int $incorrectPenalty)
    {
        if ($correctPoints <= 0 || $incorrectPenalty <= $correctPoints) {
            throw new InvalidArgumentException('Require 0 < correct points < incorrect penalty.');
        }
    }

    public function pointsFor(AnswerOutcome $outcome): int
    {
        return match ($outcome) {
            AnswerOutcome::Correct => $this->correctPoints,
            AnswerOutcome::Incorrect => -$this->incorrectPenalty,
            AnswerOutcome::Unanswered => 0,
        };
    }
}
