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

    /** Fake data in the shape of a real RailRadar response (verified 2026-11-01). */
    private function fixture(array $data = []): array
    {
        $body = json_decode(file_get_contents(base_path('tests/Fixtures/railradar/live-running.json')), true);
        $body['data'] = array_replace_recursive($body['data'], $data);

        return $body;
    }

    public function test_maps_real_response_shape(): void
    {
        $status = app(RailRadarProvider::class)->map($this->fixture(), '90001', $this->date);

        // The observation is reported; the API has no coordinates, so none are passed on.
        $this->assertSame(LocationType::Reported, $status->locationType);
        $this->assertFalse($status->hasPosition());
        $this->assertSame(RunningStatus::Running, $status->runningStatus);
        $this->assertSame(10, $status->delayMinutes);
        $this->assertNull($status->speedKmh);
        $this->assertSame('TBBB', $status->lastStationCode);
        $this->assertSame('TCCC', $status->nextStationCode);
        $this->assertSame(48.0, $status->distanceKm);
        $this->assertSame(['TAAA', 'TBBB', 'TPAS', 'TCCC'], array_column($status->routeKm, 'code'));
        $this->assertSame(60.0, $status->routeKm[2]['km']);
        $this->assertSame('2026-10-31T05:45:00+00:00', $status->reportedAt->toIso8601String());
    }

    public function test_train_at_station_has_no_route_distance(): void
    {
        $status = app(RailRadarProvider::class)->map(
            $this->fixture(['currentLocation' => ['status' => 'at-station', 'distanceFromLastStationKm' => 0]]), '90001', $this->date,
        );

        $this->assertSame(RunningStatus::AtStation, $status->runningStatus);
        $this->assertSame('TBBB', $status->lastStationCode);
        $this->assertNull($status->distanceKm);
        $this->assertSame([], $status->routeKm);
    }

    public function test_untracked_and_not_started_responses_are_predictions_not_observations(): void
    {
        $provider = app(RailRadarProvider::class);

        $this->assertNull($provider->map($this->fixture(['trackingMode' => 'none']), '90001', $this->date));
        $this->assertNull($provider->map($this->fixture(['status' => 'not-started']), '90001', $this->date));

        $cancelled = $provider->map($this->fixture(['trackingMode' => 'none', 'status' => 'cancelled']), '90001', $this->date);
        $this->assertSame(RunningStatus::Cancelled, $cancelled->runningStatus);
        $this->assertSame(LocationType::Unknown, $cancelled->locationType);
        $this->assertNull($cancelled->delayMinutes);
        $this->assertNull($cancelled->lastStationCode);
    }

    public function test_rate_limit_pauses_provider_without_further_calls(): void
    {
        Http::fake(['api.railradar.in/*' => Http::response(['message' => 'slow down'], 429, ['Retry-After' => '120'])]);
        $manager = app(ProviderManager::class);

        $this->assertNull($manager->liveStatus('90001', $this->date));
        $this->assertNull($manager->liveStatus('90002', $this->date));

        Http::assertSentCount(1);
        $this->assertTrue($manager->paused($manager->adapter('railradar')));
        $this->assertSame(429, ProviderSyncLog::query()->value('response_code'));

        $this->travel(121)->seconds();
        $this->assertFalse($manager->paused($manager->adapter('railradar')));
    }

    public function test_exhausted_monthly_quota_pauses_for_hours(): void
    {
        Http::fake(['api.railradar.in/*' => Http::response(['message' => 'quota'], 429, ['x-ratelimit-remaining-month' => '0'])]);
        $manager = app(ProviderManager::class);

        $manager->liveStatus('90001', $this->date);
        $this->travel(5)->hours();

        $this->assertTrue($manager->paused($manager->adapter('railradar')));
        $this->assertStringContainsString('quota exhausted', (string) ProviderSyncLog::query()->value('error_message'));
    }

    public function test_daily_budget_stops_calls(): void
    {
        config(['railverse.providers.railradar.daily_budget' => 2]);
        Http::fake(['api.railradar.in/*' => Http::response(['success' => true, 'data' => []])]);
        $manager = app(ProviderManager::class);

        foreach (['90001', '90002', '90003'] as $number) {
            $manager->liveStatus($number, $this->date);
        }
        // Cached answers do not count against the budget.
        $manager->liveStatus('90001', $this->date);

        Http::assertSentCount(2);
        $this->assertSame(0, $manager->budgetRemaining($manager->adapter('railradar')));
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
            'data' => ['trainNumber' => '90001', 'status' => 'running', 'trackingMode' => 'real-time', 'delayMinutes' => 5],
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
