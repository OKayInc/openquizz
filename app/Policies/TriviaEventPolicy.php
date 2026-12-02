<?php

namespace App\Policies;

use App\Models\TriviaEvent;
use App\Models\User;

class TriviaEventPolicy
{
    public function manage(User $user, TriviaEvent $event): bool
    {
        return $user->hasVerifiedEmail() && ($user->is_system_owner || $event->hosts()->whereKey($user->id)->exists());
    }

    public function inviteHost(User $user, TriviaEvent $event): bool
    {
        return $this->manage($user, $event);
    }
}
