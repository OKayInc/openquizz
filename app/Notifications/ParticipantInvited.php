<?php

namespace App\Notifications;

use App\Domain\Participants\ContestantEligibility;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Models\ParticipantInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ParticipantInvited extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $eventName, public string $reviewUrl, public string $invitationId, public int $expiresAt)
    {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $invitation = ParticipantInvitation::with(['event', 'inviter'])->find($this->invitationId);
        if ($channel !== 'mail' || $invitation === null || ! $invitation->isPending()
            || $invitation->expires_at->getTimestamp() !== $this->expiresAt
            || $notifiable->routeNotificationFor('mail') !== $invitation->email) {
            return false;
        }

        $event = $invitation->event;
        if ($event === null || ! ManageParticipantInvitations::supports($event) || ! $invitation->inviter?->can('manage', $event)) {
            return false;
        }

        $recipient = User::where('email', $invitation->email)->first();

        return $recipient === null || (! ContestantEligibility::hasConflict($recipient, $event)
            && ! $event->registrations()->where('user_id', $recipient->id)->exists());
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Trivia event participant invitation')
            ->line('You are invited to participate in '.$this->eventName.'.')
            ->line('Open the invitation, sign in or create an account using this email address, and confirm your registration before the invitation expires.')
            ->action('Review participant invitation', $this->reviewUrl);
    }
}
