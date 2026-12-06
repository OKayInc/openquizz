<?php

namespace App\Domain\Events;

use App\Domain\Identity\AuditLog;
use App\Domain\Participants\LobbyUpdates;
use App\Domain\Shared\InvalidTransition;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class PublishEvent
{
    public function __construct(private EventReadiness $readiness) {}

    public function change(User $actor, TriviaEvent $event, string $action): void
    {
        DB::transaction(function () use ($actor, $event, $action): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            abort_unless(in_array($event->state, [EventState::Draft, EventState::Scheduled], true), 422);

            $target = match ($action) {
                'publish' => EventState::Scheduled,
                'return_to_draft' => EventState::Draft,
                'cancel' => EventState::Cancelled,
                default => abort(422, 'Unsupported publication action.'),
            };

            try {
                $next = $event->state->transitionTo($target);
            } catch (InvalidTransition $exception) {
                abort(422, $exception->getMessage());
            }

            if ($next === EventState::Scheduled) {
                $review = $this->readiness->inspect($event, verifyHashes: true);
                if ($review['issues'] !== []) {
                    throw ValidationException::withMessages(['publication' => $review['issues']]);
                }
                $event->published_at = now();
            } elseif ($next === EventState::Draft) {
                if ($event->registrations()->exists()) {
                    throw ValidationException::withMessages(['publication' => 'An event with participant registrations cannot return to draft.']);
                }
                if ($event->teams()->exists()) {
                    throw ValidationException::withMessages(['publication' => 'Disband the event teams before returning this event to draft.']);
                }
                $event->published_at = null;
            }

            if ($event->state === EventState::Scheduled) {
                $event->participantInvitations()->where('status', 'pending')->update(['status' => 'revoked']);
                $event->check_in_open = false;
            }
            $event->state = $next;
            $event->save();
            AuditLog::record(match ($action) {
                'publish' => 'event.published',
                'return_to_draft' => 'event.returned_to_draft',
                'cancel' => 'event.cancelled',
            }, $actor, $event);
            LobbyUpdates::notify($event);
        });
    }
}
