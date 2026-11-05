<?php

namespace Tests\Feature;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Models\SavedTrain;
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

    public function test_reported_distance_gives_estimated_position_between_known_stations(): void
    {
        // 50 km: halfway between TBBB (40 km; 21, 76) and TPAS (60 km; 21.5, 76.5).
        $live = $this->record($this->providerStatus([
            'delayMinutes' => 10, 'lastStationCode' => 'TBBB', 'distanceKm' => 50.0,
            'routeKm' => [['code' => 'TAAA', 'km' => 0.0], ['code' => 'TBBB', 'km' => 40.0], ['code' => 'TPAS', 'km' => 60.0]],
        ]));

        $this->assertSame(LocationType::Estimated, $live->location_type);
        $this->assertSame(21.25, $live->latitude);
        $this->assertSame(76.25, $live->longitude);
    }

    public function test_route_points_missing_from_reference_data_are_skipped(): void
    {
        // TNEW (opened after 2016) is unknown: interpolate TBBB (40 km) -> TPAS (60 km) instead.
        $live = $this->record($this->providerStatus([
            'lastStationCode' => 'TNEW', 'distanceKm' => 55.0,
            'routeKm' => [['code' => 'TBBB', 'km' => 40.0], ['code' => 'TNEW', 'km' => 50.0], ['code' => 'TPAS', 'km' => 60.0]],
        ]));

        $this->assertSame(LocationType::Estimated, $live->location_type);
        $this->assertSame(21.375, $live->latitude);
    }

    public function test_train_reported_at_station_is_placed_there_as_estimated(): void
    {
        $live = $this->record($this->providerStatus(['runningStatus' => RunningStatus::AtStation, 'lastStationCode' => 'TBBB']));

        $this->assertSame(LocationType::Estimated, $live->location_type);
        $this->assertSame(21.0, $live->latitude);
        $this->assertSame(76.0, $live->longitude);
    }

    public function test_no_known_stations_or_long_gap_falls_back_to_delay_shift(): void
    {
        // Reported at 10:30 with 30 min delay -> timetable position at 10:00 = departing TAAA.
        $live = $this->record($this->providerStatus([
            'delayMinutes' => 30, 'lastStationCode' => 'TZZZ', 'distanceKm' => 50.0,
            'routeKm' => [['code' => 'TZZZ', 'km' => 40.0], ['code' => 'TYYY', 'km' => 60.0]],
        ]));
        $this->assertSame(20.0, $live->latitude);

        // Known stations, but 200 km apart: a straight line would stray from the track.
        $live = $this->record($this->providerStatus([
            'delayMinutes' => 30, 'lastStationCode' => 'TAAA', 'distanceKm' => 100.0,
            'routeKm' => [['code' => 'TAAA', 'km' => 0.0], ['code' => 'TCCC', 'km' => 200.0]],
        ]));

        $this->assertSame(LocationType::Estimated, $live->location_type);
        $this->assertSame(20.0, $live->latitude);
    }

    public function test_sync_only_calls_for_watched_trains_running_today_within_its_budget_share(): void
    {
        config([
            'railverse.providers.railradar.enabled' => true,
            'railverse.providers.railradar.api_key' => 'k',
            'railverse.providers.railradar.daily_budget' => 4,
            'railverse.providers.railradar.sync_share' => 0.5,
        ]);
        Http::fake(['api.railradar.in/*' => Http::response(['success' => true, 'data' => []])]);
        $user = User::factory()->create();

        // Now 10:30. Running: 90001 (10:00-12:10), 90002, 90003. Not yet: 90004 departs 18:00.
        $running = [$this->makeLine('90001'), $this->makeTrain('90002', [['TAAA', 20.0, 75.0, null, '09:00:00'], ['TCCC', 22.0, 77.0, '13:00:00', null]]),
            $this->makeTrain('90003', [['TAAA', 20.0, 75.0, null, '09:30:00'], ['TCCC', 22.0, 77.0, '14:00:00', null]])];
        $later = $this->makeTrain('90004', [['TAAA', 20.0, 75.0, null, '18:00:00'], ['TCCC', 22.0, 77.0, '22:00:00', null]]);
        foreach ([...$running, $later] as $train) {
            SavedTrain::query()->create(['user_id' => $user->id, 'train_id' => $train->id]);
        }

        $this->artisan('railverse:tracking:sync')->assertSuccessful();

        // Three candidates, but sync may use only half of the 4-call budget.
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/trains/90004/'));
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
            'data' => ['trainNumber' => '90001', 'status' => 'running', 'trackingMode' => 'real-time', 'delayMinutes' => 10,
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

    public function test_provider_timetable_is_preferred_for_next_station(): void
    {
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        $this->makeLine('90001');
        $body = json_decode(file_get_contents(base_path('tests/Fixtures/railradar/live-running.json')), true);
        // Provider's current timetable: TCCC at 12:40, not 12:10 as in the open dataset.
        $body['data']['route'][3]['scheduledArrival'] = '2026-10-31T12:40:00+05:30';
        Http::fake(['api.railradar.in/*' => Http::response($body)]);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.next_station.code', 'TCCC')
            ->assertJsonPath('data.next_station.schedule_source', 'provider')
            ->assertJsonPath('data.next_station.scheduled_arrival', '2026-10-31T12:40:00+05:30')
            ->assertJsonPath('data.next_station.expected_arrival', '2026-10-31T12:50:00+05:30');
    }

    public function test_expected_arrival_contradicting_the_report_is_dropped(): void
    {
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        $this->makeLine('90001');
        // Next halt TBBB is due 11:00 in the open dataset; with 0 delay it would be "expected" at 11:00,
        // but the report is from 12:00 and the train has not reached TBBB: that timetable is out of date.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Kolkata'));
        Http::fake(['api.railradar.in/*' => Http::response([
            'success' => true,
            'data' => ['trainNumber' => '90001', 'status' => 'running', 'trackingMode' => 'real-time', 'delayMinutes' => 0,
                'currentLocation' => ['stationCode' => 'TAAA', 'sequence' => 1, 'status' => 'departed'],
                'nextHalt' => ['stationCode' => 'TBBB', 'sequence' => 2],
                'lastUpdatedAt' => CarbonImmutable::now()->toIso8601String()],
        ])]);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.next_station.code', 'TBBB')
            ->assertJsonPath('data.next_station.schedule_source', 'open_dataset')
            ->assertJsonPath('data.next_station.scheduled_arrival', '2026-10-31T11:00:00+05:30')
            ->assertJsonPath('data.next_station.expected_arrival', null);
        $this->assertStringContainsString('appears out of date', implode(' ', $response->json('data.notes')));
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
