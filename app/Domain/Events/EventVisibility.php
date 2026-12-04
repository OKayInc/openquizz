<?php

namespace App\Domain\Events;

enum EventVisibility: string
{
    case Public = 'public';
    case InvitationOnly = 'invitation_only';
}
