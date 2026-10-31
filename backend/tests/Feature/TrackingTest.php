<?php

namespace Tests\Feature;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Services\AlertEvaluator;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\AlertType;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Tracking\Models\TrainStatusHistory;
use App\Domain\Tracking\Services\FreshnessEvaluator;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Trains\Models\Train;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class TrackingTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata'));
    }

    private function providerStatus(array $overrides = []): ProviderLiveStatus
    {
        return new ProviderLiveStatus(...[
            'trainNumber' => '90001',
            'journeyDate' => '2026-10-31',
            'reportedAt' => CarbonImmutable::now(),
            'runningStatus' => RunningStatus::Running,
            'locationType' => LocationType::Reported,
            ...$overrides,
        ]);
    }

    private function record(ProviderLiveStatus $status)
    {
        $manager = app(ProviderManager::class);

        return app(JourneyRecorder::class)->record(
            $this->makeLineOnce(),
            $status,
            RailwayProvider::query()->where('key', 'railradar')->first(),
            $manager->adapter('railradar'),
        );
    }

    private function makeLineOnce()
    {
        return Train::query()->where('train_number', '90001')->first() ?? $this->makeLine('90001');
    }

    public function test_coordinates_from_provider_are_classified_reported(): void
    {
        $live = $this->record($this->providerStatus(['latitude' => 20.4, 'longitude' => 75.4, 'speedKmh' => 70]));

        $this->assertSame(LocationType::Reported, $live->location_type);
        $this->assertSame(20.4, $live->latitude);
        $this->assertSame(70, $live->speed_kmh);
        $this->assertSame(1, TrainStatusHistory::query()->count());
    }

    public function test_delay_without_coordinates_is_estimated_from_shifted_timetable(): void
    {
        // Reported at 10:30 with 30 min delay -> timetable position at 10:00 = departing TAAA.
        $live = $this->record($this->providerStatus(['delayMinutes' => 30]));

        $this->assertSame(LocationType::Estimated, $live->location_type);
        $this->assertSame(20.0, $live->latitude);
        $this->assertSame(30, $live->delay_minutes);
        $this->assertNull($live->speed_kmh);
    }

    public function test_no_position_and_no_delay_is_unknown(): void
    {
        $live = $this->record($this->providerStatus());

        $this->assertSame(LocationType::Unknown, $live->location_type);
        $this->assertNull($live->latitude);
    }

    public function test_live_endpoint_serves_provider_data_with_freshness(): void
    {
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        $this->makeLine('90001');
        Http::fake(['api.railradar.in/*' => Http::response([
            'success' => true,
            // Observed 10:20 with 10 min delay -> timetable position at 10:10, between TAAA and TBBB.
            'data' => ['trainNumber' => '90001', 'status' => 'Running', 'delayMinutes' => 10,
                'lastUpdatedAt' => CarbonImmutable::now()->subMinutes(10)->toIso8601String()],
            'meta' => ['timestamp' => CarbonImmutable::now()->toIso8601String()],
        ])]);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.location.type', 'estimated')
            ->assertJsonPath('data.provider.key', 'railradar')
            ->assertJsonPath('data.provider.is_demo', false)
            ->assertJsonPath('data.delay_minutes', 10)
            ->assertJsonPath('data.freshness.state', 'stale')
            ->assertJsonPath('data.freshness.age_seconds', 600)
            ->assertJsonPath('data.next_station.scheduled_arrival', '2026-10-31T11:00:00+05:30')
            ->assertJsonPath('data.next_station.expected_arrival', '2026-10-31T11:10:00+05:30');
    }

    public function test_delay_shifting_before_departure_gives_unknown_position(): void
    {
        // Observed 10:30 with 45 min delay -> timetable 09:45, before departure: no position to show.
        $live = $this->record($this->providerStatus(['delayMinutes' => 45]));

        $this->assertSame(LocationType::Unknown, $live->location_type);
        $this->assertSame(45, $live->delay_minutes);
    }

    public function test_freshness_states(): void
    {
        $f = app(FreshnessEvaluator::class);
        $now = CarbonImmutable::now();

        $this->assertSame('fresh', $f->evaluate($now->subMinutes(2), LocationType::Reported, $now)['state']);
        $this->assertSame('stale', $f->evaluate($now->subMinutes(20), LocationType::Reported, $now)['state']);
        $this->assertSame('expired', $f->evaluate($now->subHours(2), LocationType::Estimated, $now)['state']);
        $this->assertSame('not_applicable', $f->evaluate(null, LocationType::Scheduled, $now)['state']);
        $this->assertSame('unknown', $f->evaluate(null, LocationType::Reported, $now)['state']);
    }

    public function test_delay_alert_triggers_once_and_respects_cooldown(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLineOnce();
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::DelayExceeds, 'threshold_minutes' => 20, 'is_active' => true]);

        // Recording a reported delay dispatches EvaluateTrainAlerts (sync queue in tests).
        $live = $this->record($this->providerStatus(['delayMinutes' => 30]));

        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame(0, app(AlertEvaluator::class)->evaluate($live), 'cooldown');
        $this->assertSame(1, $user->notifications()->count());
        $this->assertStringContainsString('30 min late', $user->notifications()->first()->data['message']);
    }

    public function test_alerts_never_fire_from_timetable_projections(): void
    {
        $user = User::factory()->create();
        $train = $this->makeLineOnce();
        Alert::query()->create(['user_id' => $user->id, 'train_id' => $train->id, 'alert_type' => AlertType::ApproachingStation, 'station_id' => $train->stops[1]->station_id, 'is_active' => true]);

        $live = $this->record($this->providerStatus(['locationType' => LocationType::Scheduled, 'latitude' => 20.5, 'longitude' => 75.5]));

        $this->assertSame(0, app(AlertEvaluator::class)->evaluate($live));
    }
}
