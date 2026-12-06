<?php

use App\Domain\Participants\ParticipantLobby;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;

// Let installation and diagnostic commands boot before credentials are generated.
if (config('broadcasting.default') === 'reverb' && (! config('broadcasting.connections.reverb.key') || ! config('broadcasting.connections.reverb.secret') || ! config('broadcasting.connections.reverb.app_id'))) {
    return;
}

Broadcast::channel('events.{eventId}.hosts', function (User $user, string $eventId): bool {
    if (! Str::isUuid($eventId)) {
        return false;
    }

    $event = TriviaEvent::find($eventId);

    return $event !== null && $user->can('manage', $event);
});
Broadcast::channel('users.{userId}', function (User $user, string $userId): bool {
    return Str::isUuid($userId) && $user->id === $userId;
});

Broadcast::channel('events.{eventId}.participants', function (User $user, string $eventId): bool {
    if (! Str::isUuid($eventId)) {
        return false;
    }
    $event = TriviaEvent::find($eventId);

    return $event !== null && ParticipantLobby::canView($user, $event);
});
