<?php

namespace App\Notifications;

use App\Channels\FcmChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Device push for a supervisor alert, through the app's existing FcmChannel. The stored copy is supervisor_notifications. */
class SupervisorAlertPush extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $title, private readonly string $body, private readonly string $type) {}

    public function via($notifiable): array
    {
        return [FcmChannel::class];
    }

    public function toFcm($notifiable): array
    {
        return [
            'token'             => $notifiable->fcm_token,
            'title'             => $this->title,
            'message'           => $this->body,
            'notification_type' => 'supervisor_' . $this->type,
        ];
    }
}
