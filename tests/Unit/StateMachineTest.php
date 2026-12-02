<?php

namespace Tests\Unit;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\QuestionState;
use App\Domain\Shared\InvalidTransition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StateMachineTest extends TestCase
{
    public function test_event_can_be_scheduled_started_paused_resumed_and_completed(): void
    {
        $state = EventState::Draft->transitionTo(EventState::Scheduled)
            ->transitionTo(EventState::Live)->transitionTo(EventState::Paused)
            ->transitionTo(EventState::Live)->transitionTo(EventState::Completed);
        $this->assertSame(EventState::Completed, $state);
    }

    public function test_draft_cannot_skip_scheduling(): void
    {
        $this->expectException(InvalidTransition::class);
        EventState::Draft->transitionTo(EventState::Live);
    }

    #[DataProvider('terminalEvents')]
    public function test_terminal_event_cannot_resume(EventState $state): void
    {
        $this->expectException(InvalidTransition::class);
        $state->transitionTo(EventState::Live);
    }

    public static function terminalEvents(): array
    {
        return [[EventState::Completed], [EventState::Cancelled]];
    }

    public function test_question_is_closed_before_explicit_reveal(): void
    {
        $state = QuestionState::Pending->transitionTo(QuestionState::Open)->transitionTo(QuestionState::Closed);
        $this->assertSame(QuestionState::Closed, $state);
        $this->assertSame(QuestionState::Revealed, $state->transitionTo(QuestionState::Revealed));
    }

    public function test_open_question_cannot_reveal_answers(): void
    {
        $this->expectException(InvalidTransition::class);
        QuestionState::Open->transitionTo(QuestionState::Revealed);
    }

    public function test_revealed_question_cannot_reopen(): void
    {
        $this->expectException(InvalidTransition::class);
        QuestionState::Revealed->transitionTo(QuestionState::Open);
    }

    public function test_voided_question_cannot_reopen(): void
    {
        $this->expectException(InvalidTransition::class);
        QuestionState::Open->transitionTo(QuestionState::Voided)->transitionTo(QuestionState::Open);
    }
}
