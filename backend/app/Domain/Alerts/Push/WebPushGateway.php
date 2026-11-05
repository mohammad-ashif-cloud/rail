<?php

namespace App\Domain\Alerts\Push;

use App\Domain\Alerts\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/** Web Push (RFC 8030/8291) with VAPID (RFC 8292) through minishlink/web-push. */
class WebPushGateway implements PushGateway
{
    private ?WebPush $client = null;

    public function isConfigured(): bool
    {
        return filled(config('railverse.push.vapid_public_key')) && filled(config('railverse.push.vapid_private_key'));
    }

    public function send(PushSubscription $subscription, array $payload): PushResult
    {
        if (! $this->isConfigured()) {
            return PushResult::Failed;
        }

        try {
            $report = $this->client()->sendOneNotification(
                new Subscription($subscription->endpoint, $subscription->public_key, $subscription->auth_token, $subscription->content_encoding),
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ['TTL' => (int) config('railverse.push.ttl_seconds'), 'urgency' => 'high'],
            );
        } catch (Throwable $e) {
            Log::warning('Web push failed', ['subscription' => $subscription->id, 'error' => $e->getMessage()]);

            return PushResult::Failed;
        }

        if ($report->isSuccess()) {
            return PushResult::Sent;
        }
        if ($report->isSubscriptionExpired()) {
            return PushResult::Expired;
        }
        Log::warning('Web push rejected', ['subscription' => $subscription->id, 'reason' => mb_substr($report->getReason(), 0, 300)]);

        return PushResult::Failed;
    }

    private function client(): WebPush
    {
        return $this->client ??= new WebPush(['VAPID' => [
            'subject' => config('railverse.push.subject'),
            'publicKey' => config('railverse.push.vapid_public_key'),
            'privateKey' => config('railverse.push.vapid_private_key'),
        ]]);
    }
}
