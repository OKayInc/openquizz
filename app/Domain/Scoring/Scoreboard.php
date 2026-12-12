<?php

namespace App\Domain\Scoring;

use App\Domain\Gameplay\QuestionState;
use App\Domain\Participants\ContestantEligibility;
use App\Domain\Participants\ParticipationMode;
use App\Models\LiveRound;
use App\Models\ScoreEntry;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class Scoreboard
{
    /**
     * Called inside the gameplay transaction with the event locked. Revisit the
     * entire ordered round: correcting the first right answer can change every
     * subsequent award. Each change creates a compensation, never an overwrite
     * of an earlier ledger entry. Null means uncounted, 0 a judged tie-break.
     */
    public function sync(TriviaEvent $event, LiveRound $round, ?User $actor = null): void
    {
        abort_unless($round->trivia_event_id === $event->id, 404);
        $buzzer = $round->buzzer();
        $stopAtFirst = $round->is_tiebreaker || $buzzer || $event->scoring_mode === 'first';
        $canScore = $round->state === QuestionState::Revealed
            || ($buzzer && in_array($round->state, [QuestionState::Open, QuestionState::Closed], true));
        $rules = $event->scoreRules();
        $changes = [];
        $attempts = $round->attempts()->orderBy('sequence')->get(['id', 'contestant_id', 'status', 'correct', 'awarded']);
        foreach ($attempts as $attempt) {
            $after = null;
            $eligible = ! $round->is_tiebreaker || in_array($attempt->contestant_id, $round->eligible_ids ?? [], true);
            if ($canScore && $eligible) {
                $judged = $buzzer ? $attempt->status === 'judged' : in_array($attempt->status, ['answered', 'judged'], true);
                if ($judged && $attempt->correct !== null) {
                    $outcome = $attempt->correct ? AnswerOutcome::Correct : AnswerOutcome::Incorrect;
                    $after = $round->is_tiebreaker ? 0 : $rules->pointsFor($outcome);
                    if ($stopAtFirst && $attempt->correct) {
                        $canScore = false;
                    }
                } elseif ($stopAtFirst) {
                    // A pending turn (including a timeout awaiting disclosure)
                    // cannot be jumped by someone further down the queue.
                    $canScore = false;
                }
            }
            if ($attempt->awarded !== $after) {
                $changes[$attempt->id] = [$attempt, $after];
            }
        }
        if ($changes !== []) {
            $this->post($event, $round, $actor, $changes);
        }
    }

    /** Batch each set of equal awards so a large direct round never writes one query per player. */
    private function post(TriviaEvent $event, LiveRound $round, ?User $actor, array $changes): void
    {
        $revisions = ScoreEntry::query()->whereIn('play_attempt_id', $round->attempts()->select('id'))
            ->selectRaw('play_attempt_id, MAX(revision) as last_revision')->groupBy('play_attempt_id')
            ->pluck('last_revision', 'play_attempt_id');
        $now = now()->format('Y-m-d H:i:s.u');
        $ledger = [];
        $groups = [];
        foreach ($changes as $id => [$attempt, $after]) {
            $before = $attempt->awarded;
            $old = $before ?? 0;
            $new = $after ?? 0;
            $ledger[] = [
                'id' => (string) Str::uuid7(),
                'trivia_event_id' => $event->id,
                'contestant_id' => $attempt->contestant_id,
                'play_attempt_id' => $id,
                'actor_id' => $actor?->id,
                'revision' => 1 + ($revisions[$id] ?? 0),
                'before_points' => $before,
                'after_points' => $after,
                'delta' => $new - $old,
                'correct_delta' => (int) ($new > 0) - (int) ($old > 0),
                'wrong_delta' => (int) ($new < 0) - (int) ($old < 0),
                'created_at' => $now,
            ];
            $groups[$after ?? 'ignored'][] = $id;
        }
        foreach (array_chunk($ledger, 75) as $chunk) {
            ScoreEntry::query()->insert($chunk);
        }
        foreach ($groups as $points => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $round->attempts()->whereKey($chunk)->update(['awarded' => $points === 'ignored' ? null : $points]);
            }
        }
    }

    /** Private score projection. The caller supplies the authorized scoring identity. */
    public function score(TriviaEvent $event, string $contestantId): int
    {
        return (int) ScoreEntry::query()->where('trivia_event_id', $event->id)
            ->where('contestant_id', $contestantId)->sum('delta');
    }

    /** @return list<array{id:string,name:string,points:int,correct:int,wrong:int,rank:int}> */
    public function standings(TriviaEvent $event): array
    {
        $totals = ScoreEntry::query()->where('trivia_event_id', $event->id)
            ->selectRaw('contestant_id, SUM(delta) as points, SUM(correct_delta) as right_count, SUM(wrong_delta) as wrong_count')
            ->groupBy('contestant_id')->get()->keyBy('contestant_id');
        $rows = [];
        foreach ($this->roster($event) as $member) {
            $id = $member->contestant_id;
            $total = $totals->get($id);
            $rows[$id] = [
                'id' => $id, 'name' => $member->contestant_name,
                'points' => (int) ($total?->points ?? 0),
                'correct' => (int) ($total?->right_count ?? 0),
                'wrong' => (int) ($total?->wrong_count ?? 0),
            ];
        }
        if ($rows === []) {
            return [];
        }

        $top = max(array_column($rows, 'points'));
        $leaders = array_keys(array_filter($rows, fn (array $row): bool => $row['points'] === $top));
        $winner = count($leaders) > 1 && ! $event->allow_ties ? $this->tieWinner($event, $leaders) : null;
        // Alphabetic order only stabilizes the display within a shared rank.
        $key = static function (array $row) use ($top, $winner): array {
            if ($row['points'] === $top && ($winner === null || $winner === $row['id'])) {
                return [0, 0, 0, 0];
            }

            return [1, -$row['points'], -$row['correct'], $row['wrong']];
        };
        usort($rows, static fn (array $a, array $b): int => ($key($a) <=> $key($b))
            ?: ([$a['name'], $a['id']] <=> [$b['name'], $b['id']]));
        $previous = null;
        foreach ($rows as $i => $row) {
            $place = $key($row);
            $rows[$i]['rank'] = $place === $previous ? $rows[$i - 1]['rank'] : $i + 1;
            $previous = $place;
        }

        return $rows;
    }

    /** @return list<string> Only unresolved first place requires an extra question. */
    public function tied(TriviaEvent $event): array
    {
        if ($event->allow_ties || $event->liveRounds()->where('is_tiebreaker', false)
            ->whereNotIn('state', ['revealed', 'voided'])->exists()) {
            return [];
        }
        $leaders = array_filter($this->standings($event), fn (array $row): bool => $row['rank'] === 1);

        return count($leaders) > 1 ? array_column($leaders, 'id') : [];
    }

    private function tieWinner(TriviaEvent $event, array $leaders): ?string
    {
        sort($leaders);
        $rounds = $event->liveRounds()->where('is_tiebreaker', true)->where('state', 'revealed')
            ->with(['attempts' => fn ($q) => $q->where('awarded', 0)->where('correct', true)->orderBy('sequence')])
            ->orderBy('opened_at')->orderBy('position')->get();
        foreach ($rounds as $round) {
            $field = $round->eligible_ids ?? [];
            sort($field);
            // A correction to regular points may have changed the contenders.
            if ($field === $leaders && ($winner = $round->attempts->first())
                && in_array($winner->contestant_id, $leaders, true)) {
                return $winner->contestant_id;
            }
        }

        return null;
    }

    /** Host-only analytics. */
    public function statistics(TriviaEvent $event): array
    {
        return (new PerformanceStatistics)->summarize($event, $this->roster($event));
    }

    /** Each checked-in person has both a personal and a scoring identity. */
    private function roster(TriviaEvent $event): Collection
    {
        $roster = $event->registrations()->getQuery()
            ->join('users', 'users.id', '=', 'event_registrations.user_id')
            ->whereNotNull('event_registrations.checked_in_at')
            ->whereNotIn('event_registrations.user_id', ContestantEligibility::conflictingUsers($event)->select('users.id'))
            ->select(['users.id as user_id', 'users.name', 'event_registrations.checked_in_at'])
            ->orderBy('users.name')->orderBy('users.id');
        if ($event->participation_mode === ParticipationMode::Team) {
            $roster->join('event_teams', 'event_teams.id', '=', 'event_registrations.event_team_id')
                ->where('event_teams.trivia_event_id', $event->id)
                ->addSelect(['event_teams.id as contestant_id', 'event_teams.name as contestant_name']);
        } else {
            $roster->addSelect(['users.id as contestant_id', 'users.name as contestant_name']);
        }

        return $roster->get();
    }
}
