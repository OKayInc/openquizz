<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ParticipantInvited extends Notification
{
    public function __construct(public string $eventName, public string $reviewUrl) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Trivia event participant invitation')
            ->line('You are invited to participate in '.$this->eventName.'.')
            ->line('Open the invitation, sign in or create an account using this email address, and confirm your registration. The invitation expires in seven days.')
            ->action('Review participant invitation', $this->reviewUrl);
    }
}
