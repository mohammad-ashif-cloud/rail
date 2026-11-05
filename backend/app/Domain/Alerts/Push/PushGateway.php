<?php

namespace App\Domain\Alerts\Push;

use App\Domain\Alerts\Models\PushSubscription;

/** Sends one encrypted Web Push message. Bound to WebPushGateway; tests bind a fake. */
interface PushGateway
{
    public function isConfigured(): bool;

    /** @param array<string, mixed> $payload JSON-encoded and encrypted for the subscription */
    public function send(PushSubscription $subscription, array $payload): PushResult;
}
