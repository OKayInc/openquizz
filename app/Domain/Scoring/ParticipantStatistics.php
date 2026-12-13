<?php

namespace App\Domain\Scoring;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\QuestionState;
use App\Domain\Participants\ParticipationMode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class ParticipantStatistics
{
    /**
     * One row per question the viewer was eligible to play. In personal mode,
     * a teammate's official entry never becomes an attempt by the viewer.
     */
    private function questions(User $viewer, bool $teams, ?string $eventId): iterable
    {
        return DB::table('round_exposures as x')
            ->where('x.user_id', $viewer->id)
            ->join('live_rounds as r', 'r.id', '=', 'x.live_round_id')
            ->join('trivia_events as e', 'e.id', '=', 'r.trivia_event_id')
            ->join('event_standings as s', fn (JoinClause $join) => $join
                ->on('s.trivia_event_id', '=', 'e.id')->on('s.contestant_id', '=', 'x.contestant_id'))
            ->join('event_registrations as p', fn (JoinClause $join) => $join
                ->on('p.trivia_event_id', '=', 'e.id')->on('p.user_id', '=', 'x.user_id'))
            ->leftJoin('event_teams as t', fn (JoinClause $join) => $join
                ->on('t.trivia_event_id', '=', 'e.id')->on('t.id', '=', 'p.event_team_id'))
            ->whereNotNull('p.checked_in_at')
            ->where(function ($query): void {
                $query->where(fn ($q) => $q->where('e.participation_mode', ParticipationMode::Individual->value)
                    ->whereColumn('x.contestant_id', 'x.user_id'))
                    ->orWhere(fn ($q) => $q->where('e.participation_mode', ParticipationMode::Team->value)
                        ->whereColumn('x.contestant_id', 't.id'));
            })
            ->where('r.state', QuestionState::Revealed->value)
            ->where('e.state', EventState::Completed->value)
            ->when($teams, fn ($query) => $query->where('e.participation_mode', ParticipationMode::Team->value))
            ->when($eventId, fn ($query) => $query->where('e.id', $eventId))
            ->leftJoin('play_attempts as a', function (JoinClause $join) use ($teams): void {
                $join->on('a.live_round_id', '=', 'r.id')->on('a.contestant_id', '=', 'x.contestant_id');
                if (! $teams) {
                    $join->on('a.user_id', '=', 'x.user_id');
                }
            })
            ->leftJoin('play_suggestions as g', fn (JoinClause $join) => $join
                ->on('g.live_round_id', '=', 'r.id')->on('g.user_id', '=', 'x.user_id')
                ->on('g.contestant_id', '=', 'x.contestant_id'))
            ->orderBy('s.completed_at')->orderBy('e.id')->orderBy('r.opened_at')->orderBy('r.position')
            ->select([
                'e.id', 'e.name', 't.name as team', 's.points', 's.place', 's.completed_at',
                'r.category_name', 'r.difficulty', 'a.sequence', 'a.correct', 'a.awarded',
                'a.answer_ms', 'a.buzz_ms', 'a.submitted_at', 'a.spoken_at', 'g.id as suggestion',
            ])->cursor();
    }

    public function forUser(User $viewer, bool $teams = false, ?string $eventId = null): array
    {
        $overall = new ParticipationTotals;
        $categories = $games = [];
        $difficulty = array_fill_keys(['easy', 'medium', 'hard', ''], null);
        $times = ['correct' => [], 'wrong' => [], 'buzz' => []];
        $wins = $run = $bestRun = $correctRun = $bestCorrectRun = $firstBuzzes = $suggestions = 0;

        foreach ($this->questions($viewer, $teams, $eventId) as $row) {
            if (! isset($games[$row->id])) {
                $games[$row->id] = [
                    'id' => $row->id, 'name' => $row->name, 'team' => $row->team,
                    'completed_at' => CarbonImmutable::parse($row->completed_at),
                    'place' => (int) $row->place, 'score' => (int) $row->points,
                    'totals' => new ParticipationTotals,
                ];
                $won = (int) $row->place === 1;
                $wins += (int) $won;
                $run = $won ? $run + 1 : 0;
                $bestRun = max($bestRun, $run);
            }

            $category = mb_strtolower($row->category_name ?? '');
            $level = $row->difficulty ?? '';
            $categories[$category] ??= new ParticipationTotals($row->category_name ?? 'Uncategorized');
            $difficulty[$level] ??= new ParticipationTotals(ucfirst($row->difficulty ?? 'Unrated'));
            $overall->add($row);
            $games[$row->id]['totals']->add($row);
            $categories[$category]->add($row);
            $difficulty[$level]->add($row);

            if ($row->suggestion !== null) {
                $suggestions++;
            }
            if ($row->buzz_ms !== null) {
                $times['buzz'][] = (int) $row->buzz_ms;
                $firstBuzzes += (int) ((int) $row->sequence === 1);
            }
            // A zero award is a judged tie-break. A null award was skipped.
            if ($row->awarded !== null) {
                $correctRun = $row->correct ? $correctRun + 1 : 0;
                $bestCorrectRun = max($bestCorrectRun, $correctRun);
                if ($row->answer_ms !== null && ($row->submitted_at || $row->spoken_at)) {
                    $times[$row->correct ? 'correct' : 'wrong'][] = (int) $row->answer_ms;
                }
            }
        }

        // Rank categories by observed accuracy. Unjudged categories go last.
        usort($categories, static fn (ParticipationTotals $a, ParticipationTotals $b): int => (($b->accuracy() ?? -1) <=> ($a->accuracy() ?? -1))
            ?: ($b->judged() <=> $a->judged()) ?: strcasecmp($a->label, $b->label));

        return [
            'overall' => $overall, 'events' => count($games), 'wins' => $wins,
            'win_rate' => $games ? round(100 * $wins / count($games), 1) : null,
            'win_streak' => $run, 'best_win_streak' => $bestRun,
            'correct_streak' => $correctRun, 'best_correct_streak' => $bestCorrectRun,
            'suggestions' => $suggestions, 'first_buzzes' => $firstBuzzes,
            'times' => array_map(ResponseTimes::summarize(...), $times),
            'categories' => $categories,
            'difficulty' => array_filter($difficulty),
            'history' => array_reverse(array_values($games)),
        ];
    }
}
