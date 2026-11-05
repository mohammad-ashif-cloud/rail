<?php

namespace App\Domain\Alerts\Notifications;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Push\PushGateway;
use App\Domain\Alerts\Push\WebPushChannel;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Models\User;
use Illuminate\Notifications\Notification;

class TrainAlertNotification extends Notification
{
    public function __construct(
        private readonly Alert $alert,
        private readonly TrainLiveStatus $live,
        private readonly string $message,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database'];
        if ($notifiable instanceof User && app(PushGateway::class)->isConfigured() && $notifiable->pushSubscriptions()->exists()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'alert_id' => $this->alert->id,
            'alert_type' => $this->alert->alert_type->value,
            'train_number' => $this->live->journey->train->train_number,
            'message' => $this->message,
            'location_type' => $this->live->location_type->value,
            'delay_minutes' => $this->live->delay_minutes,
            'observed_at' => $this->live->last_reported_at?->toIso8601String(),
        ];
    }

    /**
     * Payload read by the frontend service worker (public/sw.js). The body is the same provider-based message
     * as the in-app notification; the observation time is included so a late delivery is visibly old.
     *
     * @return array<string, mixed>
     */
    public function toWebPush(User $notifiable): array
    {
        $train = $this->live->journey->train;

        return [
            'title' => "{$train->train_number} {$train->name}",
            'body' => $this->message,
            'url' => "/trains/{$train->train_number}",
            // One visible notification per alert: a newer one replaces the older.
            'tag' => "alert-{$this->alert->id}",
            'observed_at' => $this->live->last_reported_at?->toIso8601String(),
        ];
    }
}
