<?php

namespace Tests\Feature;

use App\Domain\Providers\Adapters\RailRadarProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class ProviderTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    private CarbonImmutable $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        $this->date = CarbonImmutable::parse('2026-10-31');
        config([
            'railverse.providers.railradar.enabled' => true,
            'railverse.providers.railradar.api_key' => 'test-key',
            'railverse.providers.demo.enabled' => false,
        ]);
    }

    public function test_railradar_disabled_without_key(): void
    {
        config(['railverse.providers.railradar.api_key' => null]);
        $this->assertFalse(app(RailRadarProvider::class)->isConfigured());
        $this->assertSame([], app(ProviderManager::class)->available());
    }

    public function test_demo_provider_is_never_configured_in_production(): void
    {
        config(['railverse.providers.demo.enabled' => true]);
        $this->app['env'] = 'production';

        $this->assertFalse(app(ProviderManager::class)->adapter('demo')->isConfigured());
    }

    public function test_maps_valid_response_with_coordinates_as_reported(): void
    {
        $status = app(RailRadarProvider::class)->map([
            'success' => true,
            'data' => [
                'trainNumber' => '90001', 'status' => 'Running', 'delayMinutes' => 12, 'speedKmh' => 88,
                'currentLocation' => ['latitude' => 21.2, 'longitude' => 76.1],
                'lastStation' => ['code' => 'tbbb'], 'lastUpdatedAt' => '2026-10-31T05:00:00Z',
            ],
            'meta' => ['timestamp' => '2026-10-31T05:01:00Z'],
        ], '90001', $this->date);

        $this->assertSame(LocationType::Reported, $status->locationType);
        $this->assertSame(RunningStatus::Running, $status->runningStatus);
        $this->assertSame(21.2, $status->latitude);
        $this->assertSame(12, $status->delayMinutes);
        $this->assertSame('TBBB', $status->lastStationCode);
        $this->assertSame('2026-10-31T05:00:00+00:00', $status->reportedAt->toIso8601String());
    }

    public function test_rejects_invalid_envelopes(): void
    {
        $provider = app(RailRadarProvider::class);
        foreach ([null, 'oops', ['data' => []], ['success' => false]] as $body) {
            try {
                $provider->map($body, '90001', $this->date);
                $this->fail('Expected ProviderException');
            } catch (ProviderException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rejects_mismatched_train_and_missing_timestamp(): void
    {
        $this->expectException(ProviderException::class);
        app(RailRadarProvider::class)->map(['success' => true, 'data' => ['trainNumber' => '12345']], '90001', $this->date);
    }

    public function test_discards_implausible_values(): void
    {
        $status = new ProviderLiveStatus(
            trainNumber: '90001', journeyDate: '2026-10-31', reportedAt: CarbonImmutable::now(),
            runningStatus: RunningStatus::Running, locationType: LocationType::Reported,
            latitude: 51.5, longitude: -0.1, delayMinutes: 99999, speedKmh: 900,
        );

        $this->assertFalse($status->hasPosition());
        $this->assertNull($status->delayMinutes);
        $this->assertNull($status->speedKmh);
    }

    public function test_http_failure_is_logged_and_counts_towards_circuit_breaker(): void
    {
        Http::fake(['api.railradar.in/*' => Http::response(['message' => 'boom'], 500)]);
        $manager = app(ProviderManager::class);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($manager->liveStatus('90001', $this->date));
        }

        $model = RailwayProvider::query()->where('key', 'railradar')->first();
        $this->assertSame(5, $model->failure_count);
        $this->assertTrue($manager->circuitOpen($model));
        $this->assertSame(5, ProviderSyncLog::query()->where('success', false)->count());
        $this->assertStringNotContainsString('test-key', (string) ProviderSyncLog::query()->value('error_message'));

        // Circuit open: no further HTTP calls.
        $manager->liveStatus('90001', $this->date);
        Http::assertSentCount(5);
    }

    public function test_successful_call_is_cached_and_resets_failures(): void
    {
        Http::fake(['api.railradar.in/*' => Http::response([
            'success' => true,
            'data' => ['trainNumber' => '90001', 'status' => 'Running', 'delayMinutes' => 5],
            'meta' => ['timestamp' => now()->toIso8601String()],
        ])]);
        RailwayProvider::query()->where('key', 'railradar')->update(['failure_count' => 3]);

        $manager = app(ProviderManager::class);
        $first = $manager->liveStatus('90001', $this->date);
        $second = $manager->liveStatus('90001', $this->date);

        $this->assertSame(5, $first['status']->delayMinutes);
        $this->assertSame(5, $second['status']->delayMinutes);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-key'));
        $this->assertSame(0, RailwayProvider::query()->where('key', 'railradar')->value('failure_count'));
    }
}
