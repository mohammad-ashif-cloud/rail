<?php

namespace Tests\Feature;

use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainStationEvent;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * Date-aware journey status: past / current / future journeys and the per-stop timeline.
 * Provider responses come from fixtures (tests/Fixtures/railradar); no real provider is called.
 */
class JourneyStatusTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        // The fixture's report time (11:15 IST, departed TBBB 10 min late).
        $this->travelTo(CarbonImmutable::parse('2026-10-31 11:16:00', 'Asia/Kolkata'));
    }

    /** The 4-point test line with dataset route distances 0 / 40 / 60 / 80 km. */
    private function line(): Train
    {
        $train = $this->makeLine('90001');
        foreach ([0, 40, 60, 80] as $i => $km) {
            TrainRoute::query()->where('train_id', $train->id)->where('sequence', $i + 1)->update(['distance_km' => $km]);
        }

        return $train->fresh();
    }

    private function enableRailRadar(?array $body = null): void
    {
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        Http::fake(['api.railradar.in/*' => Http::response($body ?? $this->fixture())]);
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/railradar/live-running.json')), true);
    }

    /** Live-status requests to RailRadar (reference lookups such as running days are separate and cached). */
    private function liveCalls(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), '/live'))->count();
    }

    private function states($response): array
    {
        return array_column($response->json('data.stops'), 'state');
    }

    public function test_future_journey_shows_the_timetable_only_and_never_calls_providers(): void
    {
        $this->line();
        $this->enableRailRadar();

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-11-05')
            ->assertOk()
            ->assertJsonPath('data.phase', 'future')
            ->assertJsonPath('data.phase_label', 'Scheduled journey')
            ->assertJsonPath('data.location.type', 'unknown')
            ->assertJsonPath('data.location.latitude', null)
            ->assertJsonPath('data.delay_minutes', null)
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.progress.percent', null)
            ->assertJsonPath('data.progress_percent', null)
            ->assertJsonPath('data.timeline_basis', 'none')
            ->assertJsonPath('data.segment', null)
            ->assertJsonPath('data.stops.0.scheduled_departure', '2026-11-05T10:00:00+05:30')
            ->assertJsonPath('data.stops.3.scheduled_arrival', '2026-11-05T12:10:00+05:30');

        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'scheduled'], $this->states($response));
        $this->assertNotContains(true, array_column($response->json('data.stops'), 'confirmed'));
        $this->assertSame(0, $this->liveCalls(), 'no live-status call for this date');
    }

    public function test_past_journey_without_archive_shows_historical_timetable_without_claiming_passage(): void
    {
        $this->line();
        $this->enableRailRadar();

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-20')
            ->assertOk()
            ->assertJsonPath('data.phase', 'past')
            ->assertJsonPath('data.phase_label', 'Historical journey')
            ->assertJsonPath('data.running_status', 'unknown')
            ->assertJsonPath('data.location.type', 'unknown')
            ->assertJsonPath('data.delay_minutes', null)
            ->assertJsonPath('data.speed_kmh', null)
            ->assertJsonPath('data.progress.percent', null)
            ->assertJsonPath('data.stops.1.actual_arrival', null);

        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'scheduled'], $this->states($response));
        $this->assertStringContainsString('No archived running data', implode(' ', $response->json('data.notes')));
        $this->assertSame(0, $this->liveCalls(), 'no live-status call for this date');
    }

    public function test_current_journey_uses_confirmed_provider_station_events(): void
    {
        $this->line();
        $this->enableRailRadar();

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.phase', 'current')
            ->assertJsonPath('data.timeline_basis', 'reported')
            ->assertJsonPath('data.last_station.code', 'TBBB')
            ->assertJsonPath('data.last_station_reported', true)
            ->assertJsonPath('data.location.type', 'estimated')
            ->assertJsonPath('data.stops.0.confirmed', true)
            ->assertJsonPath('data.stops.0.actual_departure', '2026-10-31T10:05:00+05:30')
            ->assertJsonPath('data.stops.0.departure_delay_minutes', 5)
            ->assertJsonPath('data.stops.1.actual_arrival', '2026-10-31T11:08:00+05:30')
            ->assertJsonPath('data.stops.1.actual_departure', '2026-10-31T11:20:00+05:30')
            ->assertJsonPath('data.stops.1.arrival_delay_minutes', 8)
            // TCCC's "actualArrival" is a forecast (provenance: predicted) and must not appear.
            ->assertJsonPath('data.stops.3.actual_arrival', null)
            ->assertJsonPath('data.stops.3.confirmed', false)
            // Departed TBBB: estimated between TBBB and the next route point.
            ->assertJsonPath('data.segment.from', 'TBBB')
            ->assertJsonPath('data.segment.to', 'TPAS')
            // Route distance: TBBB is 40 of 80 km.
            ->assertJsonPath('data.progress.basis', 'route_distance')
            ->assertJsonPath('data.progress.percent', 50);

        $this->assertSame(['passed', 'current', 'upcoming', 'upcoming'], $this->states($response));
        $this->assertSame(2, TrainStationEvent::query()->count());
    }

    public function test_observed_arrival_at_the_station_the_train_stands_at_is_kept(): void
    {
        $this->line();
        $body = $this->fixture();
        $body['data']['lastUpdatedAt'] = '2026-10-31T11:12:00+05:30';
        $body['data']['currentLocation'] = ['stationCode' => 'TBBB', 'sequence' => 2, 'status' => 'at-station', 'delayMinutes' => 8];
        // Standing at the platform: not "arrived"/"departed" yet; the departure is still a forecast (after the report).
        $body['data']['route'][1]['status'] = 'at-station';
        $body['data']['route'][1]['provenance'] = 'observed';
        $body['data']['route'][1]['actualDeparture'] = '2026-10-31T11:20:00+05:30';
        $this->enableRailRadar($body);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.running_status', 'at_station')
            ->assertJsonPath('data.stops.1.actual_arrival', '2026-10-31T11:08:00+05:30')
            ->assertJsonPath('data.stops.1.arrival_delay_minutes', 8)
            ->assertJsonPath('data.stops.1.actual_departure', null);
    }

    public function test_times_at_the_current_station_need_observed_provenance(): void
    {
        $this->line();
        $body = $this->fixture();
        $body['data']['lastUpdatedAt'] = '2026-10-31T11:12:00+05:30';
        $body['data']['currentLocation'] = ['stationCode' => 'TBBB', 'sequence' => 2, 'status' => 'at-station'];
        $body['data']['route'][1]['status'] = 'at-station';
        $this->enableRailRadar($body);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.stops.1.actual_arrival', null);
    }

    public function test_archived_events_are_scoped_to_their_journey_date(): void
    {
        $this->line();
        $this->enableRailRadar();
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')->assertOk();
        $this->assertSame(1, $this->liveCalls());

        // Three days later the 31 October journey is historical: served from the archive, no provider call.
        $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00:00', 'Asia/Kolkata'));

        $archived = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.phase', 'past')
            ->assertJsonPath('data.timeline_basis', 'reported')
            ->assertJsonPath('data.stops.1.actual_arrival', '2026-10-31T11:08:00+05:30')
            ->assertJsonPath('data.freshness.state', 'expired');
        $this->assertSame(['passed', 'current', 'upcoming', 'upcoming'], $this->states($archived));
        $this->assertStringContainsString('Historical journey', implode(' ', $archived->json('data.notes')));

        // Neither the day after (past, no archive) nor a future date sees anything from 31 October.
        foreach (['2026-11-01' => 'past', '2026-11-04' => 'future'] as $date => $phase) {
            $other = $this->getJson("/api/v1/trains/90001/live?date={$date}")
                ->assertOk()
                ->assertJsonPath('data.phase', $phase)
                ->assertJsonPath('data.timeline_basis', 'none')
                ->assertJsonPath('data.last_station', null)
                ->assertJsonPath('data.delay_minutes', null)
                ->assertJsonPath('data.last_reported_at', null)
                ->assertJsonPath('data.stops.1.actual_arrival', null);
            $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'scheduled'], $this->states($other));
        }

        $this->assertSame(1, $this->liveCalls());
        $this->assertSame(1, TrainJourney::query()->count());
    }

    public function test_current_journey_without_provider_is_timetable_progress_not_passage(): void
    {
        $this->line();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata'));

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.phase', 'current')
            ->assertJsonPath('data.timeline_basis', 'timetable')
            ->assertJsonPath('data.location.type', 'scheduled')
            ->assertJsonPath('data.progress.basis', 'timetable')
            ->assertJsonPath('data.progress.percent', 23.1)
            ->assertJsonPath('data.segment.from', 'TAAA')
            ->assertJsonPath('data.segment.to', 'TBBB')
            ->assertJsonPath('data.stops.0.actual_departure', null);

        $this->assertSame(['current', 'upcoming', 'upcoming', 'upcoming'], $this->states($response));
        $this->assertNotContains(true, array_column($response->json('data.stops'), 'confirmed'));
    }

    public function test_delay_only_report_gives_an_estimated_unconfirmed_timeline(): void
    {
        $this->line();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 11:05:00', 'Asia/Kolkata'));
        // 20 min late at 11:05 -> timetable position at 10:45, between TAAA and TBBB.
        $this->enableRailRadar([
            'success' => true,
            'data' => ['trainNumber' => '90001', 'status' => 'running', 'trackingMode' => 'real-time', 'delayMinutes' => 20,
                'lastUpdatedAt' => CarbonImmutable::now()->toIso8601String()],
        ]);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.location.type', 'estimated')
            ->assertJsonPath('data.last_station_reported', false)
            ->assertJsonPath('data.timeline_basis', 'estimated')
            ->assertJsonPath('data.progress.basis', 'estimated')
            ->assertJsonPath('data.segment.from', 'TAAA')
            ->assertJsonPath('data.segment.to', 'TBBB');

        $this->assertSame(['current', 'upcoming', 'upcoming', 'upcoming'], $this->states($response));
        $this->assertNotContains(true, array_column($response->json('data.stops'), 'confirmed'));
    }

    public function test_reported_completion_marks_every_stop_passed(): void
    {
        $this->line();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:30:00', 'Asia/Kolkata'));
        $body = $this->fixture();
        $body['data']['status'] = 'completed';
        $body['data']['lastUpdatedAt'] = '2026-10-31T12:25:00+05:30';
        $body['data']['currentLocation'] = ['stationCode' => 'TCCC', 'sequence' => 4, 'status' => 'at-station'];
        $this->enableRailRadar($body);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.running_status', 'completed')
            ->assertJsonPath('data.timeline_basis', 'reported')
            ->assertJsonPath('data.progress.percent', 100)
            ->assertJsonPath('data.segment', null);

        $this->assertSame(['passed', 'passed', 'passed', 'passed'], $this->states($response));
    }

    public function test_confirmed_cancellation_is_reported_without_station_passage(): void
    {
        $this->line();
        $this->enableRailRadar([
            'success' => true,
            'data' => ['trainNumber' => '90001', 'status' => 'cancelled', 'trackingMode' => 'none',
                'lastUpdatedAt' => CarbonImmutable::now()->toIso8601String()],
        ]);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.running_status', 'cancelled')
            ->assertJsonPath('data.progress.percent', null);

        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'scheduled'], $this->states($response));
    }

    public function test_demo_data_is_never_confirmed(): void
    {
        $this->line();
        config(['railverse.providers.demo.enabled' => true]);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.provider.is_demo', true)
            ->assertJsonPath('data.timeline_basis', 'timetable')
            ->assertJsonPath('data.last_station_reported', false);

        $this->assertNotContains(true, array_column($response->json('data.stops'), 'confirmed'));
        $this->assertSame(0, TrainStationEvent::query()->count());
    }

    public function test_missing_provider_data_for_a_current_journey_falls_back_to_the_timetable(): void
    {
        $this->line();
        // Provider configured but has nothing for this train (HTTP 404).
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        Http::fake(['api.railradar.in/*' => Http::response(['success' => false], 404)]);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.phase', 'current')
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.timeline_basis', 'timetable');
    }

    public function test_midnight_crossing_journey_resolves_times_on_the_right_dates(): void
    {
        // Departs 23:00, crosses midnight before TMB. TMB/TMC are on day 2; TMX lags a day offset in the data.
        $this->makeTrain('90003', [
            ['TMA', 20.0, 75.0, null, '23:00:00', 1],
            ['TMB', 20.5, 75.5, '00:30:00', '00:40:00', 2],
            ['TMX', 20.8, 75.8, '01:20:00', '01:21:00', 1],
            ['TMC', 21.0, 76.0, '02:00:00', null, 2],
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:35:00', 'Asia/Kolkata'));

        // Started yesterday and still under way: current, at TMB per the timetable.
        $yesterday = $this->getJson('/api/v1/trains/90003/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.phase', 'current')
            ->assertJsonPath('data.running_status', 'at_station')
            ->assertJsonPath('data.stops.0.scheduled_departure', '2026-10-31T23:00:00+05:30')
            ->assertJsonPath('data.stops.1.scheduled_arrival', '2026-11-01T00:30:00+05:30')
            ->assertJsonPath('data.stops.2.scheduled_arrival', '2026-11-01T01:20:00+05:30')
            ->assertJsonPath('data.stops.3.scheduled_arrival', '2026-11-01T02:00:00+05:30');
        $this->assertSame(['passed', 'current', 'upcoming', 'upcoming'], $this->states($yesterday));

        // Today's journey has not started; it is not confused with yesterday's.
        $today = $this->getJson('/api/v1/trains/90003/live?date=2026-11-01')
            ->assertOk()
            ->assertJsonPath('data.phase', 'current')
            ->assertJsonPath('data.running_status', 'not_started')
            ->assertJsonPath('data.stops.1.scheduled_arrival', '2026-11-02T00:30:00+05:30');
        $this->assertSame(['upcoming', 'upcoming', 'upcoming', 'upcoming'], $this->states($today));

        // Once its arrival plus the late-running grace has passed, yesterday's journey is historical.
        $this->travelTo(CarbonImmutable::parse('2026-11-01 14:30:00', 'Asia/Kolkata'));
        $this->getJson('/api/v1/trains/90003/live?date=2026-10-31')->assertOk()->assertJsonPath('data.phase', 'past');
    }

    public function test_actual_times_later_than_the_report_are_discarded_as_forecasts(): void
    {
        $reportedAt = CarbonImmutable::parse('2026-10-31 11:15:00', 'Asia/Kolkata');
        $status = new ProviderLiveStatus(
            trainNumber: '90001',
            journeyDate: '2026-10-31',
            reportedAt: $reportedAt,
            runningStatus: RunningStatus::Running,
            locationType: LocationType::Reported,
            stationEvents: [
                ['code' => 'TAAA', 'sequence' => 1, 'actual_departure' => $reportedAt->subHour(), 'departure_delay' => 5],
                ['code' => 'TCCC', 'sequence' => 4, 'actual_arrival' => $reportedAt->addHour(), 'arrival_delay' => 10],
                ['code' => 'TBBB', 'sequence' => 2, 'actual_arrival' => $reportedAt->subMinutes(5), 'arrival_delay' => 99999],
            ],
        );

        $this->assertSame(['TAAA', 'TBBB'], array_column($status->stationEvents, 'code'));
        $this->assertNull($status->stationEvents[1]['arrival_delay']);
    }
}
