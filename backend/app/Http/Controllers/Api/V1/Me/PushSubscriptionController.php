<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domain\Alerts\Models\PushSubscription;
use App\Domain\Alerts\Push\PushGateway;
use App\Domain\Alerts\Push\PushResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePushSubscriptionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function __construct(private readonly PushGateway $gateway) {}

    /** Public: whether push is available and the VAPID public key the browser subscribes with. */
    public function config(): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => $this->gateway->isConfigured(),
            'public_key' => $this->gateway->isConfigured() ? config('railverse.push.vapid_public_key') : null,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => $this->gateway->isConfigured(),
            'subscriptions' => $request->user()->pushSubscriptions()->count(),
        ]]);
    }

    public function store(StorePushSubscriptionRequest $request): JsonResponse
    {
        abort_unless($this->gateway->isConfigured(), 503, 'Push notifications are not configured on this server.');

        $user = $request->user();
        $endpoint = $request->validated('endpoint');
        $hash = PushSubscription::hashEndpoint($endpoint);
        $existing = PushSubscription::query()->where('endpoint_hash', $hash)->first();
        $max = (int) config('railverse.push.max_subscriptions_per_user');
        if ($existing === null && $user->pushSubscriptions()->count() >= $max) {
            abort(422, "Push is already enabled on {$max} browsers. Turn it off on one first.");
        }

        // An endpoint belongs to one browser: re-subscribing from another account moves it.
        PushSubscription::query()->updateOrCreate(['endpoint_hash' => $hash], [
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'public_key' => $request->validated('keys.p256dh'),
            'auth_token' => $request->validated('keys.auth'),
            'content_encoding' => $request->validated('content_encoding') ?? 'aes128gcm',
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
        ]);

        return response()->json(['data' => ['subscribed' => true]], $existing ? 200 : 201);
    }

    /** POST with the endpoint in the body (the session proxy forwards bodies on POST only). */
    public function remove(Request $request): JsonResponse
    {
        $endpoint = $request->validate(['endpoint' => ['required', 'string', 'max:2048']])['endpoint'];
        $request->user()->pushSubscriptions()->where('endpoint_hash', PushSubscription::hashEndpoint($endpoint))->delete();

        return response()->json(null, 204);
    }

    /** Sends a clearly labelled test message to this user's browsers (contains no railway data). */
    public function test(Request $request): JsonResponse
    {
        abort_unless($this->gateway->isConfigured(), 503, 'Push notifications are not configured on this server.');

        $sent = 0;
        foreach ($request->user()->pushSubscriptions()->get() as $subscription) {
            $result = $this->gateway->send($subscription, [
                'title' => 'RailVerse test notification',
                'body' => 'Push notifications work on this browser. This is a test, not a train alert.',
                'url' => '/my-trains',
                'tag' => 'test',
            ]);
            if ($result === PushResult::Expired) {
                $subscription->delete();
            } elseif ($result === PushResult::Sent) {
                $sent++;
            }
        }

        return response()->json(['data' => ['sent' => $sent]]);
    }
}
