<?php

namespace App\Domain\Participants;

enum ParticipationMode: string
{
    case Individual = 'individual';
    case Team = 'team';
}
