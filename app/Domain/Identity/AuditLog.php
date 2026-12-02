<?php

namespace App\Domain\Identity;

use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AuditLog
{
    public static function record(
        string $action,
        ?User $actor = null,
        ?TriviaEvent $event = null,
        ?User $subject = null,
        ?int $invitationId = null,
    ): void {
        DB::table('audit_entries')->insert([
            'action' => $action,
            'actor_id' => $actor?->id,
            'subject_user_id' => $subject?->id,
            'trivia_event_id' => $event?->id,
            'invitation_id' => $invitationId,
            'created_at' => now(),
        ]);
    }
}
