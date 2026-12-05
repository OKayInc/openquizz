<?php

namespace App\Domain\Participants;

use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ContestantEligibility
{
    public const CONFLICT_MESSAGE = 'Anyone who has hosted this event is ineligible to compete in it.';

    public static function hasConflict(User $user, TriviaEvent $event): bool
    {
        return self::conflictingUsers($event)->whereKey($user->id)->exists();
    }

    /** @return Builder<User> */
    public static function conflictingUsers(TriviaEvent $event): Builder
    {
        $formerHosts = DB::table('audit_entries')
            ->select('subject_user_id')
            ->where('trivia_event_id', $event->id)
            ->whereIn('action', ['host.accepted', 'host.removed']);

        return User::query()->where(function (Builder $users) use ($event, $formerHosts): void {
            $users->whereKey($event->created_by)
                ->orWhereHas('hostedEvents', fn (Builder $events) => $events->whereKey($event->id))
                ->orWhereIn('users.id', $formerHosts);
        });
    }
}
