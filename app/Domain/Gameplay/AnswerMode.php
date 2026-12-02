<?php

namespace App\Domain\Gameplay;

enum AnswerMode: string
{
    case Direct = 'direct';
    case Buzzer = 'buzzer';
}
