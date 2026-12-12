<?php

namespace App\Domain\Participants;

use App\Domain\Billing\RefundPolicy;
use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Identity\AuditLog;
use App\Models\EventDeregistration;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class DeregisterParticipants
{
    public static function preview(TriviaEvent $event, ?CarbonInterface $at = null): array
    {
        $ids = $event->registrations()->orderBy('id')->pluck('id');

        return [
            'count' => $ids->count(),
            'snapshot' => hash('sha256', RefundPolicy::quote($event, $at).'|'.$ids->implode('|')),
        ];
    }

    public function withdraw(User $actor, TriviaEvent $event, ?string $registrationId = null, ?string $refundQuote = null): bool
    {
        return DB::transaction(function () use ($actor, $event, $registrationId, $refundQuote): bool {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail(), 403);
            abort_unless($event->state === EventState::Scheduled, 404);

            $entry = $event->registrations()->where('user_id', $actor->id)->first();
            if ($entry === null) {
                abort_unless($event->visibility === EventVisibility::Public, 404);

                return false;
            }
            if ($registrationId !== null && $entry->id !== $registrationId) {
                return false;
            }
            // An old form without a registration ID cannot identify a replacement signup.
            if ($registrationId === null && DB::table('audit_entries')->where('trivia_event_id', $event->id)
                ->where('subject_user_id', $actor->id)->whereIn('action', ['participant.withdrew', 'participant.removed', 'participant.removed_by_cli'])->exists()) {
                throw ValidationException::withMessages(['registration_id' => 'Reopen your registration to confirm withdrawal of your current signup.']);
            }

            $at = now()->toImmutable();
            $this->checkRefundQuote($event, $refundQuote, $at);
            $this->recordRemoval($actor, $event, $entry, $actor, 'self', $at);
            LobbyUpdates::notify($event);

            return true;
        });
    }

    public function remove(User $actor, TriviaEvent $event, string $registrationId, ?string $refundQuote = null): void
    {
        DB::transaction(function () use ($actor, $event, $registrationId, $refundQuote): void {
            $event = $this->lockManagedEvent($actor, $event);
            $entry = $event->registrations()->with('user:id')->findOrFail($registrationId);
            $at = now()->toImmutable();
            $this->checkRefundQuote($event, $refundQuote, $at);
            $this->recordRemoval($actor, $event, $entry, $entry->user, 'host', $at);
            LobbyUpdates::notify($event);
        });
    }

    public function removeAll(User $actor, TriviaEvent $event, string $snapshot): int
    {
        return DB::transaction(function () use ($actor, $event, $snapshot): int {
            $event = $this->lockManagedEvent($actor, $event);
            $at = now()->toImmutable();
            $preview = self::preview($event, $at);
            if (! hash_equals($preview['snapshot'], $snapshot)) {
                throw ValidationException::withMessages(['snapshot' => 'The roster or refund rate changed. Review the updated details and confirm again.']);
            }

            $entries = $event->registrations()->with('user:id');
            foreach ($entries->lazyById(200) as $entry) {
                $this->recordRemoval($actor, $event, $entry, $entry->user, 'host', $at);
            }
            if ($preview['count'] > 0) {
                LobbyUpdates::notify($event);
            }

            return $preview['count'];
        });
    }

    private function lockManagedEvent(User $actor, TriviaEvent $event): TriviaEvent
    {
        $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
        $manager = User::query()->lockForUpdate()->findOrFail($actor->id);
        Gate::forUser($manager)->authorize('manage', $event);
        abort_unless($event->state === EventState::Scheduled, 422, 'Only scheduled events accept registration changes.');

        return $event;
    }

    private function checkRefundQuote(TriviaEvent $event, ?string $refundQuote, CarbonInterface $at): void
    {
        if ($event->payment_required && ($refundQuote === null || ! hash_equals(RefundPolicy::quote($event, $at), $refundQuote))) {
            throw ValidationException::withMessages(['refund_quote' => 'Review the current refund percentage and confirm deregistration again.']);
        }
    }

    private function recordRemoval(User $actor, TriviaEvent $event, EventRegistration $entry, User $participant, string $kind, CarbonInterface $at): void
    {
        $removal = new EventDeregistration;
        $removal->registration_id = $entry->id;
        $removal->trivia_event_id = $event->id;
        $removal->user_id = $participant->id;
        $removal->removed_by = $actor->id;
        $removal->removal_kind = $kind;
        $removal->refund_policy = $event->payment_required ? $event->refund_policy : null;
        $removal->refund_terms = $event->payment_required ? $event->refund_terms : null;
        $removal->event_scheduled_at = $event->scheduled_at;
        $removal->refund_basis_points = RefundPolicy::basisPoints($event, $at);
        $removal->refund_status = RefundPolicy::removalStatus($event, $at);
        $removal->created_at = $at;
        $removal->save();
        ManageTeams::clearCaptain($event, $entry);
        $entry->delete();
        AuditLog::record($kind === 'self' ? 'participant.withdrew' : 'participant.removed', $actor, $event, $participant);
    }
}
