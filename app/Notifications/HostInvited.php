<?php

namespace App\Notifications;

use App\Models\HostInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HostInvited extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $eventName, public string $invitationId, public int $expiresAt)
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
        $invitation = HostInvitation::with('event')->find($this->invitationId);
        if ($channel !== 'mail' || $invitation === null || ! $invitation->isPending()
            || $invitation->expires_at->getTimestamp() !== $this->expiresAt
            || $notifiable->routeNotificationFor('mail') !== $invitation->email) {
            return false;
        }

        $event = $invitation->event;
        $inviter = User::find($invitation->invited_by);

        return $event !== null && $inviter?->can('inviteHost', $event)
            && ! $event->hosts()->where('users.email', $invitation->email)->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Trivia event co-host invitation')
            ->line('You have been invited to co-host: '.$this->eventName)
            ->line('Sign in or register using this email address, verify it, and accept the invitation on your dashboard before it expires.')
            ->action('Open dashboard', route('dashboard'));
    }
}
