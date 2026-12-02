<?php

namespace Tests\Unit;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\AnswerWindow;
use App\Domain\Gameplay\QuestionState;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AnswerWindowTest extends TestCase
{
    public function test_deadline_is_exclusive_at_microsecond_precision(): void
    {
        $open = new DateTimeImmutable('2026-10-18T12:00:00.000000Z');
        $close = new DateTimeImmutable('2026-10-18T12:00:30.000000Z');
        $window = new AnswerWindow($open, $close);
        $accepts = fn (DateTimeImmutable $time) => $window->accepts(EventState::Live, QuestionState::Open, $time);
        $this->assertFalse($accepts($open->modify('-1 microsecond')));
        $this->assertTrue($accepts($open));
        $this->assertTrue($accepts($close->modify('-1 microsecond')));
        $this->assertFalse($accepts($close));
        $this->assertFalse($accepts($close->modify('+1 microsecond')));
    }

    public function test_closed_or_paused_games_reject_otherwise_timely_answers(): void
    {
        $now = new DateTimeImmutable('2026-10-18T12:00:10Z');
        $window = new AnswerWindow($now->modify('-10 seconds'), $now->modify('+20 seconds'));
        $this->assertFalse($window->accepts(EventState::Paused, QuestionState::Open, $now));
        $this->assertFalse($window->accepts(EventState::Completed, QuestionState::Open, $now));
        $this->assertFalse($window->accepts(EventState::Live, QuestionState::Closed, $now));
        $this->assertFalse($window->accepts(EventState::Live, QuestionState::Revealed, $now));
    }

    public function test_window_rejects_zero_duration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $time = new DateTimeImmutable;
        new AnswerWindow($time, $time);
    }
}
