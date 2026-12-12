<?php

namespace App\Domain\Scoring;

use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class CatalogueStatistics
{
    /** The caller authorizes the versions. No player, answer, score or event identifiers leave this projection. */
    public function forList(iterable $versions): array
    {
        $ids = [];
        foreach ($versions as $version) {
            $ids[] = $version instanceof CatalogueVersion ? $version->id : $version;
        }
        if (! $ids) {
            return [];
        }

        // Two bindings per version. Keep large banks below SQLite's parameter limit.
        if (count($ids) > 400) {
            $result = [];
            foreach (array_chunk($ids, 400) as $batch) {
                $result += $this->forList($batch);
            }

            return $result;
        }

        $rounds = $this->rounds()->whereIn('r.catalogue_version_id', $ids);
        $query = DB::table('catalogue_versions as v')
            ->leftJoinSub($rounds, 'results', 'results.catalogue_version_id', '=', 'v.id')
            ->whereIn('v.id', $ids)->groupBy('v.id', 'v.difficulty')->select('v.id', 'v.difficulty');
        $output = [];
        foreach ($this->totals($query)->get() as $row) {
            $output[$row->id] = $this->metrics($row);
        }

        return $output;
    }

    public function forVersion(CatalogueVersion $version): array
    {
        return DB::transaction(function () use ($version): array {
            $summary = $this->forList([$version])[$version->id];
            $times = ['correct' => [], 'wrong' => [], 'buzz' => []];
            $attempts = $this->completed()->where('r.catalogue_version_id', $version->id)
                ->join('play_attempts as a', 'a.live_round_id', '=', 'r.id')
                ->select('a.buzz_ms', 'a.answer_ms', 'a.correct', 'a.awarded', 'a.submitted_at', 'a.spoken_at');
            foreach ($attempts->cursor() as $attempt) {
                if ($attempt->buzz_ms !== null) {
                    $times['buzz'][] = $attempt->buzz_ms;
                }
                // A speaking timeout may have a penalty and a full clock value
                // without an actual response. Never use that as an answer time.
                if ($attempt->awarded !== null && ($attempt->submitted_at || $attempt->spoken_at)) {
                    $times[$attempt->correct ? 'correct' : 'wrong'][] = $attempt->answer_ms;
                }
            }
            $summary['times'] = array_map(ResponseTimes::summarize(...), $times);

            return $summary;
        });
    }

    /** The controller limits hosts to one managed event. Only owners see platform totals. */
    public function byCategory(?TriviaEvent $event): LengthAwarePaginator
    {
        $rounds = $this->rounds()->when($event, fn (Builder $query) => $query->where('r.trivia_event_id', $event->id));
        $query = DB::query()->fromSub($rounds, 'results')->select('category_name')
            ->groupBy('category_name')->orderByDesc('appearances')->orderBy('category_name');

        return $this->totals($query)->paginate(25)
            ->through(fn (object $row): array => ['category' => $row->category_name, ...$this->metrics($row)]);
    }

    private function completed(): Builder
    {
        return DB::table('live_rounds as r')->join('trivia_events as e', 'e.id', '=', 'r.trivia_event_id')
            ->where('r.state', 'revealed')->where('e.state', 'completed')->whereNotNull('r.opened_at');
    }

    /** Count an appearance even with no attempts. Never multiply a team answer by the number of members. */
    private function rounds(): Builder
    {
        $keys = ['r.id', 'r.catalogue_version_id', 'r.category_name', 'r.contestant_count',
            'r.is_tiebreaker', 'e.scoring_mode'];
        $query = $this->completed()->leftJoin('play_attempts as a', 'a.live_round_id', '=', 'r.id')
            ->groupBy([...$keys, 'r.question_snapshot->answer_mode'])->select($keys)
            ->addSelect('r.question_snapshot->answer_mode as mode')
            ->selectRaw('COUNT(a.id) as attempts, COUNT(a.awarded) as judged')
            ->selectRaw('COUNT(CASE WHEN a.submitted_at IS NOT NULL OR a.spoken_at IS NOT NULL THEN 1 END) as submissions')
            ->selectRaw('COUNT(CASE WHEN a.awarded IS NOT NULL AND a.correct = 1 THEN 1 END) as right_count')
            ->selectRaw('SUM(CASE WHEN a.awarded IS NOT NULL AND a.correct = 1 AND a.buzz_ms IS NULL
                THEN a.answer_ms * 1.0 / NULLIF(r.duration_seconds * 1000, 0) END) as time_fraction')
            ->selectRaw('COUNT(CASE WHEN a.awarded IS NOT NULL AND a.correct = 1 AND a.buzz_ms IS NULL THEN a.answer_ms END) as timed');
        foreach (['correct' => 1, 'wrong' => 0] as $label => $result) {
            $sample = "CASE WHEN a.awarded IS NOT NULL AND a.correct = $result AND (a.submitted_at IS NOT NULL OR a.spoken_at IS NOT NULL) THEN a.answer_ms END";
            $query->selectRaw("SUM($sample) as {$label}_ms, COUNT($sample) as {$label}_samples");
        }

        return $query;
    }

    private function totals(Builder $query): Builder
    {
        return $query->selectRaw('COUNT(results.id) as appearances, SUM(contestant_count) as exposures,
            SUM(attempts) as attempts, SUM(submissions) as submissions, SUM(judged) as judged, SUM(right_count) as right_count,
            SUM(time_fraction) / NULLIF(SUM(timed), 0) as mean_fraction,
            SUM(correct_ms) * 1.0 / NULLIF(SUM(correct_samples), 0) as mean_correct,
            SUM(wrong_ms) * 1.0 / NULLIF(SUM(wrong_samples), 0) as mean_wrong')
            ->selectRaw("SUM(CASE WHEN mode = 'direct' AND scoring_mode = 'all' AND is_tiebreaker = 0
                THEN contestant_count - attempts ELSE 0 END) as missed");
    }

    private function metrics(object $row): array
    {
        $judged = (int) $row->judged;
        $correct = (int) $row->right_count;
        $exposures = (int) $row->exposures;
        $unanswered = $exposures - (int) $row->attempts;
        // Only direct, score-all rounds offer everyone an independent chance.
        // Missing such a chance lowers the estimate. Queue cutoffs do not.
        $automatic = null;
        if ($judged >= 10) {
            $success = $correct / ($judged + (int) $row->missed);
            $automatic = match (true) {
                $success < 0.4 => 'hard',
                $success >= 0.7 && ($row->mean_fraction === null || $row->mean_fraction <= 0.75) => 'easy',
                default => 'medium',
            };
        }

        return [
            'appearances' => (int) $row->appearances,
            'exposures' => $exposures,
            'submissions' => (int) $row->submissions,
            'judged' => $judged,
            'correct' => $correct,
            'wrong' => $judged - $correct,
            'unanswered' => $unanswered,
            'skipped' => (int) $row->attempts - $judged,
            'accuracy' => $judged ? round(100 * $correct / $judged, 2) : null,
            'wrong_percent' => $judged ? round(100 * ($judged - $correct) / $judged, 2) : null,
            'unanswered_percent' => $exposures ? round(100 * $unanswered / $exposures, 2) : null,
            'mean_correct' => $row->mean_correct,
            'mean_wrong' => $row->mean_wrong,
            'automatic' => $automatic,
            'difficulty' => $row->difficulty ?? $automatic,
        ];
    }
}
