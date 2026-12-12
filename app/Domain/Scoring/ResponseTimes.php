<?php

namespace App\Domain\Scoring;

final class ResponseTimes
{
    /** Millisecond samples, with modes grouped by elapsed whole second. */
    public static function summarize(iterable $times, int $bucketMs = 1000): ?array
    {
        $values = [];
        $buckets = [];
        foreach ($times as $time) {
            if ($time !== null) {
                $values[] = (int) $time;
                $bucket = intdiv((int) $time, $bucketMs);
                $buckets[$bucket] = ($buckets[$bucket] ?? 0) + 1;
            }
        }
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $peak = max($buckets);
        $modes = $peak > 1 ? array_keys($buckets, $peak, true) : [];
        sort($modes, SORT_NUMERIC);
        $n = count($values);

        return [
            'count' => $n,
            'min' => $values[0],
            'max' => $values[$n - 1],
            'mean' => round(array_sum($values) / $n, 2),
            'median' => ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2,
            'modes' => $modes,
        ];
    }
}
