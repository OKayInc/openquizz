<?php

namespace Tests\Unit;

use App\Domain\Scoring\AnswerOutcome;
use App\Domain\Scoring\ScoreRules;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScoringRulesTest extends TestCase
{
    public function test_wrong_answer_costs_more_than_correct_answer_and_no_answer_is_zero(): void
    {
        $rules = new ScoreRules(10, 15);
        $this->assertSame(10, $rules->pointsFor(AnswerOutcome::Correct));
        $this->assertSame(-15, $rules->pointsFor(AnswerOutcome::Incorrect));
        $this->assertSame(0, $rules->pointsFor(AnswerOutcome::Unanswered));
        $this->assertLessThan(0, $rules->pointsFor(AnswerOutcome::Correct) + $rules->pointsFor(AnswerOutcome::Incorrect));
    }

    #[DataProvider('invalidRules')]
    public function test_invalid_scoring_rules_are_rejected(int $correct, int $penalty): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScoreRules($correct, $penalty);
    }

    public static function invalidRules(): array
    {
        return [[0, 15], [-10, 15], [10, 10], [10, 9], [10, -15]];
    }
}
