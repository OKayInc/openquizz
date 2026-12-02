<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HostInvited extends Notification
{
    public function __construct(public string $eventName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Trivia event co-host invitation')
            ->line('You have been invited to co-host: '.$this->eventName)
            ->line('Sign in or register using this email address, verify it, and accept the invitation on your dashboard within seven days.')
            ->action('Open dashboard', route('dashboard'));
    }
}
