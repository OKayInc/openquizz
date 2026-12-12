<?php

namespace App\Domain\Scoring;

use App\Models\LiveRound;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RoundExposures
{
    /**
     * Capture eligibility once under the event lock. Members share one scoring
     * opportunity, but each member has a separate private attendance history.
     * During upgrade the round is already open, so apply the M5 check-in cut-off.
     */
    public static function record(LiveRound $round, Collection $roster): int
    {
        $field = $round->is_tiebreaker ? array_flip($round->eligible_ids ?? []) : null;
        $contestants = [];
        $batch = [];
        foreach ($roster as $member) {
            if (($field !== null && ! isset($field[$member->contestant_id]))
                || ($round->opened_at && $member->checked_in_at > $round->opened_at)) {
                continue;
            }
            $contestants[$member->contestant_id] = true;
            $batch[] = [
                'id' => (string) Str::uuid7(),
                'live_round_id' => $round->id,
                'user_id' => $member->user_id,
                'contestant_id' => $member->contestant_id,
            ];
            if (count($batch) === 200) {
                DB::table('round_exposures')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('round_exposures')->insert($batch);
        }

        return count($contestants);
    }
}
