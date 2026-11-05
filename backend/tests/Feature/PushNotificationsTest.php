<?php

namespace Tests\Feature;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Models\PushSubscription;
use App\Domain\Alerts\Push\PushGateway;
use App\Domain\Alerts\Push\PushResult;
use App\Domain\Alerts\Services\AlertEvaluator;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\AlertType;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Trains\Models\Train;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class PushNotificationsTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    private FakePushGateway $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata'));
        $this->push = new FakePushGateway;
        $this->app->instance(PushGateway::class, $this->push);
    }

    private function subscription(User $user, string $endpoint = 'https://push.example.test/send/abc'): PushSubscription
    {
        return PushSubscription::query()->create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'BTestKey',
            'auth_token' => 'TestAuth',
        ]);
    }

    private function record(Train $train, array $overrides = [], string $provider = 'railradar')
    {
        return app(JourneyRecorder::class)->record(
            $train,
            new ProviderLiveStatus(...[
                'trainNumber' => $train->train_number,
                'journeyDate' => '2026-10-31',
                'reportedAt' => CarbonImmutable::now(),
                'runningStatus' => RunningStatus::Running,
                'locationType' => LocationType::Reported,
                ...$overrides,
            ]),
            RailwayProvider::query()->where('key', $provider)->first(),
            app(ProviderManager::class)->adapter($provider),
        );
    }

    public function test_public_config_reveals_the_key_only_when_push_is_configured(): void
    {
        $this->push->configured = false;
        $this->getJson('/api/v1/push/config')->assertOk()->assertExactJson(['data' => ['enabled' => false, 'public_key' => null]]);

        $this->push->configured = true;
        config(['railverse.push.vapid_public_key' => 'BTestPublicKey']);
        $this->getJson('/api/v1/push/config')->assertJsonPath('data.public_key', 'BTestPublicKey');
    }

    public function test_subscriptions_are_validated_deduplicated_limited_and_removable(): void
    {
        $body = ['endpoint' => 'https://push.example.test/send/abc', 'keys' => ['p256dh' => 'BTestKey', 'auth' => 'TestAuth'], 'content_encoding' => 'aes128gcm'];
        $this->postJson('/api/v1/me/push-subscriptions', $body)->assertUnauthorized();

        Sanctum::actingAs($user = User::factory()->create());
        $this->postJson('/api/v1/me/push-subscriptions', [...$body, 'endpoint' => 'http://push.example.test/x'])->assertStatus(422);
        $this->postJson('/api/v1/me/push-subscriptions', [...$body, 'keys' => ['p256dh' => 'bad key!', 'auth' => 'x']])->assertStatus(422);

        $this->postJson('/api/v1/me/push-subscriptions', $body)->assertCreated();
        $this->postJson('/api/v1/me/push-subscriptions', $body)->assertOk();
        $this->assertSame(1, PushSubscription::query()->count());
        $this->getJson('/api/v1/me/push-subscriptions')->assertJsonPath('data.subscriptions', 1);

        config(['railverse.push.max_subscriptions_per_user' => 1]);
        $this->postJson('/api/v1/me/push-subscriptions', [...$body, 'endpoint' => 'https://push.example.test/send/other'])->assertStatus(422);

        // Another user cannot remove this subscription by guessing the endpoint.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/me/push-subscriptions/remove', ['endpoint' => $body['endpoint']])->assertNoContent();
        $this->assertSame(1, PushSubscription::query()->count());

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/me/push-subscriptions/remove', ['endpoint' => $body['endpoint']])->assertNoContent();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_subscribing_is_refused_when_push_is_not_configured(): void
    {
        $this->push->configured = false;
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/me/push-subscriptions', ['endpoint' => 'https://push.example.test/send/abc', 'keys' => ['p256dh' => 'BTestKey', 'auth' => 'TestAuth']])
            ->assertStatus(503);
    }

    public function test_alert_is_pushed_and_expired_subscriptions_are_removed(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLine('90001');
        $this->subscription($user);
        $this->subscription($user, 'https://push.example.test/send/gone');
        $this->push->results = ['https://push.example.test/send/gone' => PushResult::Expired];
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::DelayExceeds, 'threshold_minutes' => 20, 'is_active' => true]);

        $this->record($train, ['delayMinutes' => 30]);

        $this->assertSame(1, $user->notifications()->count());
        $this->assertCount(2, $this->push->sent);
        $payload = $this->push->sent[0]['payload'];
        $this->assertSame('/trains/90001', $payload['url']);
        $this->assertStringContainsString('30 min late', $payload['body']);
        $this->assertNotNull($payload['observed_at']);
        $this->assertSame(['https://push.example.test/send/abc'], PushSubscription::query()->pluck('endpoint')->all());
    }

    public function test_alert_is_stored_in_app_without_push_subscriptions(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLine('90001');
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::DelayExceeds, 'threshold_minutes' => 20, 'is_active' => true]);

        $this->record($train, ['delayMinutes' => 30]);

        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame([], $this->push->sent);
    }

    public function test_provider_reported_cancellation_alerts_once_per_cooldown(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLine('90001');
        $this->subscription($user);
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::Cancelled, 'is_active' => true]);
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::DelayExceeds, 'threshold_minutes' => 5, 'is_active' => true]);

        // A cancellation arrives without a position (RailRadar passes it on as LocationType::Unknown).
        $live = $this->record($train, ['runningStatus' => RunningStatus::Cancelled, 'locationType' => LocationType::Unknown, 'delayMinutes' => 60]);

        $this->assertSame(1, $user->notifications()->count(), 'only the cancellation alert, not the delay alert');
        $message = $user->notifications()->first()->data['message'];
        $this->assertStringContainsString('reported cancelled', $message);
        $this->assertStringNotContainsString('RailRadar', $message, 'the data source is not named to users');
        $this->assertCount(1, $this->push->sent);

        $this->travel(6)->hours();
        $this->assertSame(0, app(AlertEvaluator::class)->evaluate($live->fresh()), 'cancellation cooldown');
    }

    public function test_running_train_does_not_trigger_cancellation_alert(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLine('90001');
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::Cancelled, 'is_active' => true]);

        $this->record($train, ['delayMinutes' => 10]);

        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_cancellation_alert_can_be_created_without_threshold_or_station(): void
    {
        $this->makeLine('90001');
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/me/alerts', ['train_number' => '90001', 'alert_type' => 'cancelled'])
            ->assertCreated()
            ->assertJsonPath('data.alert_type', 'cancelled');
    }

    public function test_test_notification_contains_no_railway_data(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $this->subscription($user);

        $this->postJson('/api/v1/me/push-subscriptions/test')->assertOk()->assertJsonPath('data.sent', 1);
        $this->assertSame('test', $this->push->sent[0]['payload']['tag']);
        $this->assertStringContainsString('not a train alert', $this->push->sent[0]['payload']['body']);
    }
}

class FakePushGateway implements PushGateway
{
    public bool $configured = true;

    /** @var array<string, PushResult> endpoint => result (default Sent) */
    public array $results = [];

    /** @var list<array{endpoint: string, payload: array<string, mixed>}> */
    public array $sent = [];

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function send(PushSubscription $subscription, array $payload): PushResult
    {
        $this->sent[] = ['endpoint' => $subscription->endpoint, 'payload' => $payload];

        return $this->results[$subscription->endpoint] ?? PushResult::Sent;
    }
}
