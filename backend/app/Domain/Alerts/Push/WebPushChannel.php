<?php

namespace App\Domain\Alerts\Push;

use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Notification channel: delivers `toWebPush()` to every browser the user subscribed.
 * Subscriptions the push service reports as gone are deleted.
 */
class WebPushChannel
{
    public function __construct(private readonly PushGateway $gateway) {}

    public function send(object $notifiable, Notification $notification): int
    {
        if (! $notifiable instanceof User || ! $this->gateway->isConfigured() || ! method_exists($notification, 'toWebPush')) {
            return 0;
        }

        $payload = $notification->toWebPush($notifiable);
        $sent = 0;
        foreach ($notifiable->pushSubscriptions()->get() as $subscription) {
            $result = $this->gateway->send($subscription, $payload);
            if ($result === PushResult::Sent) {
                $subscription->forceFill(['last_success_at' => now()])->save();
                $sent++;
            } elseif ($result === PushResult::Expired) {
                $subscription->delete();
            }
        }

        return $sent;
    }
}
