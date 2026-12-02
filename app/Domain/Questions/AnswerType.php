<?php

namespace App\Domain\Questions;

enum AnswerType: string
{
    case MultipleChoice = 'multiple_choice';
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
}
