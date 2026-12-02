<?php

use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Let installation and diagnostic commands boot before credentials are generated.
if (config('broadcasting.default') === 'reverb' && (! config('broadcasting.connections.reverb.key') || ! config('broadcasting.connections.reverb.secret') || ! config('broadcasting.connections.reverb.app_id'))) {
    return;
}

Broadcast::channel('events.{eventId}.hosts', function (User $user, string $eventId): bool {
    $event = TriviaEvent::find($eventId);

    return $event !== null && $user->can('manage', $event);
});
Broadcast::channel('users.{userId}', function (User $user, string $userId): bool {
    return (string) $user->id === $userId;
});
