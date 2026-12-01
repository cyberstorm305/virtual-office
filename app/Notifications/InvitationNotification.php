<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitationNotification extends Notification
{
    public function __construct(public string $url) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You are invited to '.config('app.name'))
            ->line('You have been invited to '.config('app.name').'.')
            ->action('Accept invitation', $this->url)
            ->line('This link works once and expires in '.Invitation::VALID_DAYS.' days.');
    }
}
