<?php

namespace App\Domain\Scoring;

use stdClass;

/** Counts for a participant, a team, a single game or a question category. */
final class ParticipationTotals
{
    public int $seen = 0;

    public int $attempts = 0;

    public int $submitted = 0;

    public int $correct = 0;

    public int $wrong = 0;

    public int $points = 0;

    public function __construct(public readonly string $label = '') {}

    public function add(stdClass $row): void
    {
        $this->seen++;
        if ($row->sequence === null) {
            return;
        }
        $this->attempts++;
        if ($row->submitted_at || $row->spoken_at) {
            $this->submitted++;
        }
        if ($row->awarded !== null) {
            $this->points += (int) $row->awarded;
            if ($row->correct) {
                $this->correct++;
            } else {
                $this->wrong++;
            }
        }
    }

    public function judged(): int
    {
        return $this->correct + $this->wrong;
    }

    public function accuracy(): ?float
    {
        return $this->judged() ? round(100 * $this->correct / $this->judged(), 1) : null;
    }

    public function participation(): ?float
    {
        return $this->seen ? round(100 * $this->attempts / $this->seen, 1) : null;
    }
}
