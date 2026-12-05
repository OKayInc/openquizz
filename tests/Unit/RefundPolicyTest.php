<?php

namespace Tests\Unit;

use App\Domain\Billing\RefundPolicy;
use App\Models\TriviaEvent;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class RefundPolicyTest extends TestCase
{
    private function event(): TriviaEvent
    {
        return (new TriviaEvent)->forceFill([
            'id' => '2454e4c9-9758-4e03-a82a-31e11cc9c29d',
            'payment_required' => true,
            'scheduled_at' => '2027-01-10 12:00:00',
            'refund_policy' => 'custom',
            'refund_terms' => [
                'base_bps' => 0,
                'tiers' => [
                    ['cutoff_minutes' => 2880, 'bps' => 10000],
                    ['cutoff_minutes' => 0, 'bps' => 7550],
                    ['cutoff_minutes' => -60, 'bps' => 125],
                ],
            ],
        ]);
    }

    public function test_before_at_and_after_start_cutoffs_include_the_exact_instant(): void
    {
        $event = $this->event();
        $cases = [
            '2027-01-08T11:59:59.999999Z' => 10000,
            '2027-01-08T12:00:00.000000Z' => 10000,
            '2027-01-08T12:00:00.000001Z' => 7550,
            '2027-01-10T07:00:00.000000-05:00' => 7550,
            '2027-01-10T12:00:00.000001Z' => 125,
            '2027-01-10T13:00:00.000000Z' => 125,
            '2027-01-10T13:00:00.000001Z' => 0,
        ];
        foreach ($cases as $time => $bps) {
            $this->assertSame($bps, RefundPolicy::basisPoints($event, CarbonImmutable::parse($time)), $time);
        }

        $start = CarbonImmutable::parse('2027-01-10T12:00:00Z');
        $this->assertStringContainsString('75.5%', RefundPolicy::notice($event, $start));
        $description = RefundPolicy::termsDescription($event);
        foreach (['100%', '2 days before', '75.5%', '1.25%', '1 hour after', '0% after the last cutoff'] as $text) {
            $this->assertStringContainsString($text, $description);
        }
        $this->assertSame('awaiting_payment_check', RefundPolicy::removalStatus($event, $start));
        $this->assertSame('not_refundable', RefundPolicy::removalStatus($event, $start->addHours(2)));
    }

    public function test_48_hour_cutoff_uses_elapsed_time_across_a_daylight_saving_change(): void
    {
        $event = $this->event();
        $event->scheduled_at = '2025-03-10 16:00:00';

        $this->assertStringContainsString('2025-03-08 11:00 America/Toronto (UTC-05:00)', RefundPolicy::termsDescription($event, 'America/Toronto'));
        $this->assertStringContainsString('2025-03-08 08:00 America/Vancouver (UTC-08:00)', RefundPolicy::termsDescription($event, 'America/Vancouver'));
        $cutoff = CarbonImmutable::parse('2025-03-08 11:00:00', 'America/Toronto');
        $this->assertSame(10000, RefundPolicy::basisPoints($event, $cutoff));
        $this->assertSame(7550, RefundPolicy::basisPoints($event, $cutoff->addSecond()));
    }

    public function test_an_unscheduled_event_can_use_a_flat_percentage_but_cannot_resolve_timed_terms(): void
    {
        $event = $this->event();
        $event->scheduled_at = null;
        $this->assertNull(RefundPolicy::basisPoints($event));
        $this->assertSame('policy_unset', RefundPolicy::removalStatus($event));

        $event->refund_terms = ['base_bps' => 1, 'tiers' => []];
        $this->assertSame(1, RefundPolicy::basisPoints($event));
        $this->assertStringContainsString('0.01%', RefundPolicy::notice($event));
        $this->assertSame('0%', RefundPolicy::formatPercentage(0));
        $this->assertSame('100%', RefundPolicy::formatPercentage(10000));
    }

    public function test_only_canonical_tiers_are_applied_and_invalid_or_missing_policies_stay_unresolved(): void
    {
        $event = $this->event();
        $tier = ['cutoff_minutes' => 60, 'bps' => 5000];
        $badTerms = [
            null,
            ['base_bps' => -1, 'tiers' => []],
            ['base_bps' => 10001, 'tiers' => []],
            ['base_bps' => '5000', 'tiers' => []],
            ['base_bps' => 0, 'tiers' => [$tier, $tier]],
            ['base_bps' => 0, 'tiers' => [$tier, ['cutoff_minutes' => 70, 'bps' => 5000]]],
            ['base_bps' => 0, 'tiers' => [['cutoff_minutes' => 10.5, 'bps' => 1000]]],
            ['base_bps' => 0, 'tiers' => [['cutoff_minutes' => 1, 'bps' => 10001]]],
            ['base_bps' => 0, 'tiers' => [['cutoff_minutes' => -RefundPolicy::MAX_CUTOFF_MINUTES - 1, 'bps' => 0]]],
            ['base_bps' => 0, 'tiers' => array_fill(0, RefundPolicy::MAX_TIERS + 1, $tier)],
        ];
        foreach ($badTerms as $terms) {
            $event->refund_terms = $terms;
            $this->assertFalse(RefundPolicy::validTerms($terms));
            $this->assertNull(RefundPolicy::basisPoints($event));
            $this->assertSame('policy_unset', RefundPolicy::removalStatus($event));
        }

        $event->refund_policy = null;
        $this->assertNull(RefundPolicy::basisPoints($event));
        $this->assertSame('policy_unset', RefundPolicy::removalStatus($event));
        $event->refund_policy = 'full_refund';
        $this->assertSame(10000, RefundPolicy::basisPoints($event));
        $event->refund_policy = 'no_refund';
        $this->assertSame(0, RefundPolicy::basisPoints($event));
        $event->payment_required = false;
        $this->assertNull(RefundPolicy::basisPoints($event));
        $this->assertSame('not_applicable', RefundPolicy::removalStatus($event));
    }

    public function test_quote_changes_for_the_applied_rate_or_policy_and_ignores_object_key_order(): void
    {
        $event = $this->event();
        $cutoff = CarbonImmutable::parse('2027-01-08T12:00:00Z');
        $quote = RefundPolicy::quote($event, $cutoff);
        $this->assertSame($quote, RefundPolicy::quote($event, $cutoff->subHour()));
        $this->assertNotSame($quote, RefundPolicy::quote($event, $cutoff->addMicrosecond()));
        $this->assertSame($quote, RefundPolicy::quote($event, $cutoff->setTimezone('America/Toronto')));

        $event->refund_terms = [
            'tiers' => array_map(fn (array $tier) => array_reverse($tier, true), $event->refund_terms['tiers']),
            'base_bps' => 0,
        ];
        $this->assertSame($quote, RefundPolicy::quote($event, $cutoff));
        $event->refund_terms = array_replace($event->refund_terms, ['base_bps' => 1000]);
        $this->assertNotSame($quote, RefundPolicy::quote($event, $cutoff));
    }
}
