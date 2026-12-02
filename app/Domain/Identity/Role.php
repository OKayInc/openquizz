<?php

namespace App\Domain\Identity;

enum Role: string
{
    case Owner = 'owner';
    case Host = 'host';
    case Participant = 'participant';
}
