<?php

namespace App\Domain\Alerts\Notifications;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Tracking\Models\TrainLiveStatus;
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
        return ['database'];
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
}
