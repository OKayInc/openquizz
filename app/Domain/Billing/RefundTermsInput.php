<?php

namespace App\Domain\Billing;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RefundTermsInput
{
    private const UNIT_MINUTES = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    public static function parse(array $input): ?array
    {
        $percentage = ['numeric', 'between:0,100', 'regex:/\A[0-9]{1,3}(?:\.[0-9]{1,2})?\z/'];
        $valid = Validator::make($input, [
            'refund_base_percent' => ['nullable', 'required_with:refund_tiers', ...$percentage],
            'refund_tiers' => ['sometimes', 'array', 'max:'.RefundPolicy::MAX_TIERS],
            'refund_tiers.*' => ['required', 'array:amount,unit,direction,percent'],
            'refund_tiers.*.amount' => ['required', 'integer', 'min:0', 'max:'.RefundPolicy::MAX_CUTOFF_MINUTES],
            'refund_tiers.*.unit' => ['required', Rule::in(array_keys(self::UNIT_MINUTES))],
            'refund_tiers.*.direction' => ['required', Rule::in(['before', 'after'])],
            'refund_tiers.*.percent' => ['required', ...$percentage],
        ])->validate();

        if (! isset($valid['refund_base_percent'])) {
            return null;
        }

        $byCutoff = [];
        foreach ($valid['refund_tiers'] ?? [] as $index => $row) {
            $minutes = (int) $row['amount'] * self::UNIT_MINUTES[$row['unit']];
            if ($minutes > RefundPolicy::MAX_CUTOFF_MINUTES) {
                throw ValidationException::withMessages(["refund_tiers.$index.amount" => 'The refund cutoff is too far from the event start.']);
            }
            $cutoff = $row['direction'] === 'before' ? $minutes : -$minutes;
            if (isset($byCutoff[$cutoff])) {
                throw ValidationException::withMessages(["refund_tiers.$index.amount" => 'Each refund cutoff must be a different time.']);
            }
            $byCutoff[$cutoff] = ['cutoff_minutes' => $cutoff, 'bps' => self::basisPoints((string) $row['percent'])];
        }
        krsort($byCutoff, SORT_NUMERIC);

        return ['base_bps' => self::basisPoints((string) $valid['refund_base_percent']), 'tiers' => array_values($byCutoff)];
    }

    private static function basisPoints(string $percent): int
    {
        [$whole, $fraction] = array_pad(explode('.', $percent, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function forForm(mixed $terms): array
    {
        if (! RefundPolicy::validTerms($terms)) {
            return ['base' => '', 'tiers' => []];
        }

        $rows = [];
        foreach ($terms['tiers'] as $tier) {
            $minutes = abs($tier['cutoff_minutes']);
            $unit = 'minutes';
            if ($minutes > 0 && $minutes % 1440 === 0) {
                $unit = 'days';
            } elseif ($minutes > 0 && $minutes % 60 === 0) {
                $unit = 'hours';
            }
            $rows[] = [
                'amount' => intdiv($minutes, self::UNIT_MINUTES[$unit]),
                'unit' => $unit,
                'direction' => $tier['cutoff_minutes'] >= 0 ? 'before' : 'after',
                'percent' => number_format($tier['bps'] / 100, 2, '.', ''),
            ];
        }

        return ['base' => number_format($terms['base_bps'] / 100, 2, '.', ''), 'tiers' => $rows];
    }
}
