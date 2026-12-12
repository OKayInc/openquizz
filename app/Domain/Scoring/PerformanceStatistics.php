<?php

namespace App\Domain\Scoring;

use App\Models\TriviaEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Statistics are derived from final attempts, so a correction replaces its previous result. */
final class PerformanceStatistics
{
    public function summarize(TriviaEvent $event, Collection $roster): array
    {
        $revealed = $event->liveRounds()->where('state', 'revealed');
        $rounds = (clone $revealed)->orderBy('position')
            ->get(['id', 'position', 'opened_at', 'is_tiebreaker', 'eligible_ids']);
        $attempts = DB::table('play_attempts')->whereIn('live_round_id', (clone $revealed)->select('id'))
            ->get(['live_round_id', 'user_id', 'awarded', 'correct', 'buzz_ms', 'answer_ms']);
        $suggestions = DB::table('play_suggestions')->whereIn('live_round_id', (clone $revealed)->select('id'))
            ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->pluck('total', 'user_id');

        $byPerson = $attempts->groupBy('user_id');
        $individuals = [];
        foreach ($roster as $member) {
            $individuals[] = [
                'id' => $member->user_id,
                'name' => $member->name,
                'suggestions' => (int) ($suggestions[$member->user_id] ?? 0),
                ...$this->metrics($byPerson->get($member->user_id, collect())),
            ];
        }

        $byRound = $attempts->groupBy('live_round_id');
        $questions = [];
        foreach ($rounds as $round) {
            $eligible = $round->is_tiebreaker
                ? count($round->eligible_ids ?? [])
                : $roster->filter(fn ($m): bool => $m->checked_in_at <= $round->opened_at)->pluck('contestant_id')->unique()->count();
            $questions[] = [
                'number' => $round->position,
                'eligible' => $eligible,
                'tiebreaker' => $round->is_tiebreaker,
                ...$this->metrics($byRound->get($round->id, collect())),
            ];
        }

        return ['individuals' => $individuals, 'questions' => $questions];
    }

    private function metrics(Collection $attempts): array
    {
        // Count every buzz/submission, but do not label skipped turns as wrong.
        $counted = $attempts->whereNotNull('awarded');
        $correct = $counted->filter(fn ($item): bool => (bool) $item->correct)->count();
        $buzz = $this->distribution($attempts->pluck('buzz_ms'));
        $answer = $this->distribution($attempts->pluck('answer_ms'));

        return [
            'attempts' => $attempts->count(),
            'counted' => $counted->count(),
            'correct' => $correct,
            'wrong' => $counted->count() - $correct,
            'correct_percent' => $counted->isEmpty() ? null : round(100 * $correct / $counted->count(), 2),
            'avg_buzz_ms' => $buzz['mean'] ?? null,
            'avg_answer_ms' => $answer['mean'] ?? null,
            'buzz_ms' => $buzz,
            'answer_ms' => $answer,
        ];
    }

    private function distribution(Collection $times): ?array
    {
        $values = $times->filter(fn ($value): bool => $value !== null)->map(fn ($time): int => (int) $time)->all();
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $frequencies = array_count_values($values);
        $peak = max($frequencies);
        $n = count($values);

        return [
            'count' => $n,
            'min' => $values[0],
            'max' => $values[$n - 1],
            'mean' => round(array_sum($values) / $n, 2),
            'median' => ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2,
            'modes' => $peak > 1 ? array_keys($frequencies, $peak, true) : [],
        ];
    }
}
