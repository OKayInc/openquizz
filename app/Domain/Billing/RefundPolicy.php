<?php

namespace App\Domain\Billing;

use App\Models\TriviaEvent;
use Carbon\CarbonInterface;

enum RefundPolicy: string
{
    case FullRefund = 'full_refund';
    case NoRefund = 'no_refund';
    case Custom = 'custom';

    public const MAX_TIERS = 50;

    public const MAX_CUTOFF_MINUTES = 5256000;

    public function label(): string
    {
        return match ($this) {
            self::FullRefund => 'Full refund of the admission fee paid',
            self::NoRefund => 'No refund on deregistration',
            self::Custom => 'Custom refund percentages and deadlines',
        };
    }

    public static function validTerms(mixed $terms): bool
    {
        if (! is_array($terms) || count($terms) !== 2 || ! self::validRate($terms['base_bps'] ?? null)) {
            return false;
        }
        $tiers = $terms['tiers'] ?? null;
        if (! is_array($tiers) || ! array_is_list($tiers) || count($tiers) > self::MAX_TIERS) {
            return false;
        }

        $previous = self::MAX_CUTOFF_MINUTES + 1;
        foreach ($tiers as $tier) {
            if (! is_array($tier) || count($tier) !== 2 || ! self::validRate($tier['bps'] ?? null)) {
                return false;
            }
            $minutes = $tier['cutoff_minutes'] ?? null;
            if (! is_int($minutes) || $minutes < -self::MAX_CUTOFF_MINUTES || $minutes >= $previous) {
                return false;
            }
            $previous = $minutes;
        }

        return true;
    }

    private static function validRate(mixed $bps): bool
    {
        return is_int($bps) && $bps >= 0 && $bps <= 10000;
    }

    public static function basisPoints(TriviaEvent $event, ?CarbonInterface $at = null): ?int
    {
        if (! $event->payment_required) {
            return null;
        }

        return match (self::tryFrom((string) $event->refund_policy)) {
            self::FullRefund => 10000,
            self::NoRefund => 0,
            self::Custom => self::customRate($event, $at ?? now()),
            null => null,
        };
    }

    private static function customRate(TriviaEvent $event, CarbonInterface $at): ?int
    {
        $terms = $event->refund_terms;
        if (! self::validTerms($terms)) {
            return null;
        }
        if ($terms['tiers'] === []) {
            return $terms['base_bps'];
        }
        $start = $event->scheduled_at;
        if ($start === null) {
            return null;
        }

        // Compare UTC instants, including the exact microsecond at the cutoff.
        $secondsUntilStart = $start->getTimestamp() - $at->getTimestamp();
        if ($start->micro < $at->micro) {
            $secondsUntilStart--;
        }
        foreach ($terms['tiers'] as $tier) {
            if ($secondsUntilStart >= $tier['cutoff_minutes'] * 60) {
                return $tier['bps'];
            }
        }

        return $terms['base_bps'];
    }

    public static function formatPercentage(int $bps): string
    {
        return rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.').'%';
    }

    public static function termsDescription(TriviaEvent $event): string
    {
        if (! $event->payment_required) {
            return 'Free admission.';
        }
        $policy = self::tryFrom((string) $event->refund_policy);
        if ($policy === self::FullRefund) {
            return 'The refund rate is 100% at any time.';
        }
        if ($policy === self::NoRefund) {
            return 'The refund rate is 0% at any time.';
        }
        $terms = $event->refund_terms;
        if ($policy !== self::Custom || ! self::validTerms($terms)) {
            return 'Refund terms are unavailable for this event.';
        }
        if ($terms['tiers'] === []) {
            return 'The refund rate is '.self::formatPercentage($terms['base_bps']).' at any time.';
        }

        $start = $event->localScheduledStart();
        $parts = [];
        foreach ($terms['tiers'] as $tier) {
            $cutoff = self::cutoffLabel($tier['cutoff_minutes']);
            if ($start !== null) {
                $deadline = $start->utc()->subMinutes($tier['cutoff_minutes'])->setTimezone($start->getTimezone());
                $cutoff .= ' — '.$deadline->format('Y-m-d H:i e').' (UTC'.$deadline->format('P').')';
            }
            $parts[] = ($parts === [] ? '' : 'Then ').self::formatPercentage($tier['bps']).' through '.$cutoff.'.';
        }
        $parts[] = self::formatPercentage($terms['base_bps']).' after the last cutoff.';

        return implode(' ', $parts);
    }

    private static function cutoffLabel(int $minutes): string
    {
        if ($minutes === 0) {
            return 'the scheduled start';
        }
        $absolute = abs($minutes);
        [$value, $unit] = match (true) {
            $absolute % 1440 === 0 => [intdiv($absolute, 1440), 'day'],
            $absolute % 60 === 0 => [intdiv($absolute, 60), 'hour'],
            default => [$absolute, 'minute'],
        };

        return $value.' '.$unit.($value === 1 ? '' : 's').($minutes > 0 ? ' before' : ' after').' the scheduled start';
    }

    public static function notice(TriviaEvent $event, ?CarbonInterface $at = null): string
    {
        if (! $event->payment_required) {
            return 'Free admission.';
        }
        $bps = self::basisPoints($event, $at);
        if ($bps === null) {
            return 'The refund rate could not be determined for this event. Deregistration leaves the refund decision unresolved.';
        }

        $rate = self::formatPercentage($bps);

        return "The current refund rate is {$rate} of the admission fee actually paid. The final rate is determined when deregistration is confirmed.";
    }

    public static function quote(TriviaEvent $event, ?CarbonInterface $at = null): string
    {
        return hash('sha256', json_encode([
            $event->getKey(),
            (bool) $event->payment_required,
            $event->refund_policy,
            self::canonicalTerms($event->refund_terms),
            $event->scheduled_at?->format('U.u'),
            self::basisPoints($event, $at),
        ], JSON_THROW_ON_ERROR));
    }

    private static function canonicalTerms(mixed $terms): mixed
    {
        if (! is_array($terms)) {
            return $terms;
        }
        if (! array_is_list($terms)) {
            ksort($terms, SORT_STRING);
        }

        return array_map(self::canonicalTerms(...), $terms);
    }

    public static function removalStatus(TriviaEvent $event, ?CarbonInterface $at = null): string
    {
        if (! $event->payment_required) {
            return 'not_applicable';
        }

        return match (self::basisPoints($event, $at)) {
            null => 'policy_unset',
            0 => 'not_refundable',
            default => 'awaiting_payment_check',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'awaiting_payment_check' => 'Refund subject to payment verification',
            'not_refundable' => 'No refund under the event policy',
            'policy_unset' => 'Refund terms could not be determined',
            'not_applicable' => 'Not applicable',
            default => 'Unknown refund status',
        };
    }
}
