<?php

namespace App\Domain\Scoring;

enum AnswerOutcome: string
{
    case Correct = 'correct';
    case Incorrect = 'incorrect';
    case Unanswered = 'unanswered';
}
