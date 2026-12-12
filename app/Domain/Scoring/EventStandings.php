<?php

namespace App\Domain\Scoring;

use App\Models\TriviaEvent;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EventStandings
{
    /** Persist the final ranks once, under the event lock, including shared wins and play-offs. */
    public static function record(TriviaEvent $event, Scoreboard $board, DateTimeInterface $completedAt): void
    {
        foreach (array_chunk($board->standings($event), 100) as $batch) {
            DB::table('event_standings')->insert(array_map(fn (array $result): array => [
                'id' => (string) Str::uuid7(),
                'trivia_event_id' => $event->id,
                'contestant_id' => $result['id'],
                'points' => $result['points'],
                'place' => $result['rank'],
                'completed_at' => $completedAt->format('Y-m-d H:i:s.u'),
            ], $batch));
        }
    }
}
