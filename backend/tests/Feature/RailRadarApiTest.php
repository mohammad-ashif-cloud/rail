<?php

namespace Tests\Feature;

use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\RailRadar\RailRadarClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * RailRadar-backed endpoints (schedule, track, punctuality, coaches, seats, fare, disruptions, boards,
 * trains between, search, PNR). Responses are sanitised fixtures of real responses (2026-11-02).
 */
class RailRadarApiTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'test-key']);
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata')); // a Saturday
        $this->makeLine('90001');
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/railradar/{$name}.json")), true);
    }

    /** @param  array<string, mixed>  $routes  URL pattern (after the base URL) => response body or Http response */
    private function fake(array $routes): void
    {
        $fakes = [];
        foreach ($routes as $pattern => $response) {
            $fakes['api.railradar.in/v1/'.$pattern] = is_array($response) ? Http::response($response) : $response;
        }
        Http::fake($fakes + ['api.railradar.in/*' => Http::response(['success' => false], 404)]);
    }

    public function test_track_geometry_follows_the_track_and_drops_points_outside_india(): void
    {
        $body = $this->fixture('route-geojson');
        $body['data']['geojson']['geometry']['coordinates'][] = [0.0, 0.0]; // not in India
        $this->fake(['trains/90001/route*' => $body]);

        $this->getJson('/api/v1/trains/90001/track')
            ->assertOk()
            ->assertJsonPath('meta.status', 'ok')
            ->assertJsonPath('meta.provider.name', 'RailRadar API')
            ->assertJsonCount(6, 'data.coordinates')
            ->assertJsonPath('data.coordinates.0', [75, 20]);

        // Cached for days: a second request does not call the provider.
        $this->getJson('/api/v1/trains/90001/track')->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'format=geojson') && $r->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_schedule_maps_running_days_classes_and_platforms(): void
    {
        $this->fake(['trains/90001?*' => $this->fixture('train-details')]);

        $this->getJson('/api/v1/trains/90001/schedule')
            ->assertOk()
            ->assertJsonPath('data.train.run_days', ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'])
            ->assertJsonPath('data.train.classes', ['2A', '3A', '3E', 'SL', '2S'])
            ->assertJsonPath('data.route.0.station.code', 'TAAA')
            ->assertJsonPath('data.route.0.platform', '1')
            ->assertJsonPath('data.route.0.departure', '08:10');
    }

    public function test_running_days_decide_whether_a_timetable_projection_is_shown(): void
    {
        // Saturday journey; the current timetable lists Monday only.
        $details = $this->fixture('train-details');
        $details['data']['train']['runDays'] = ['mon'];
        $this->fake(['trains/90001?*' => $details, 'trains/90001/live*' => Http::response(['success' => false], 404)]);

        $response = $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.running_days_verified', true)
            ->assertJsonPath('data.runs_on_date', false)
            ->assertJsonPath('data.running_days', ['mon'])
            ->assertJsonPath('data.phase_label', 'Not scheduled on this date')
            ->assertJsonPath('data.location.type', 'unknown')
            ->assertJsonPath('data.progress.percent', null)
            ->assertJsonPath('data.timeline_basis', 'none');
        $this->assertStringContainsString('not expected to run', implode(' ', $response->json('data.notes')));

        // Next Monday it runs: the (future) timetable is shown as scheduled.
        $this->getJson('/api/v1/trains/90001/live?date=2026-11-02')
            ->assertOk()
            ->assertJsonPath('data.runs_on_date', true)
            ->assertJsonPath('data.phase_label', 'Scheduled journey');
    }

    public function test_a_reported_run_wins_over_the_running_days(): void
    {
        $details = $this->fixture('train-details');
        $details['data']['train']['runDays'] = ['mon'];
        $this->fake(['trains/90001?*' => $details, 'trains/90001/live*' => $this->fixture('live-running')]);
        $this->travelTo(CarbonImmutable::parse('2026-10-31 11:16:00', 'Asia/Kolkata'));

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.runs_on_date', false)
            ->assertJsonPath('data.timeline_basis', 'reported')
            ->assertJsonPath('data.provider.key', 'railradar');
    }

    public function test_punctuality_report(): void
    {
        $this->fake(['trains/90001/delay*' => $this->fixture('train-delay')]);

        $this->getJson('/api/v1/trains/90001/punctuality')
            ->assertOk()
            ->assertJsonPath('data.summary.average_arrival_delay_minutes', 33)
            ->assertJsonPath('data.summary.punctuality_percent', 14.3)
            ->assertJsonPath('data.summary.max_delay_station.delay_minutes', 53)
            ->assertJsonPath('data.stations.0.average_departure_delay_minutes', 7)
            ->assertJsonPath('data.basis', 'NTES 7-day rolling statistics');
    }

    public function test_coach_formation_for_the_train_and_at_a_station(): void
    {
        $this->fake(['trains/90001/coaches/TBBB*' => $this->fixture('coaches-station'), 'trains/90001/coaches*' => $this->fixture('coaches')]);

        $this->getJson('/api/v1/trains/90001/coaches')
            ->assertOk()
            ->assertJsonPath('data.coaches.0.code', 'ENG')
            ->assertJsonPath('data.coaches.0.category', 'loco')
            ->assertJsonPath('data.station', null)
            ->assertJsonMissingPath('data.blueprints');

        $this->getJson('/api/v1/trains/90001/coaches?station=tbbb')
            ->assertOk()
            ->assertJsonPath('data.station.platform', '1')
            ->assertJsonPath('data.reversal', false);

        $this->getJson('/api/v1/trains/90001/coaches?station=<x>')->assertStatus(422);
    }

    public function test_seat_availability_and_fare(): void
    {
        $this->fake(['trains/90001/seats*' => $this->fixture('seats'), 'trains/90001/fare*' => $this->fixture('fare')]);
        $query = 'from=taaa&to=TCCC&date=2026-11-09&class=3a';

        $this->getJson("/api/v1/trains/90001/seats?{$query}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.quota_code', 'GN')
            ->assertJsonPath('data.calendar.0.status_code', 'RAC')
            ->assertJsonPath('data.calendar.0.waitlist_number', 87)
            ->assertJsonPath('data.calendar.5.status_code', 'REGRET');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/seats') && str_contains($r->url(), 'source=TAAA')
            && str_contains($r->url(), 'classCode=3A') && str_contains($r->url(), 'quotaCode=GN'));

        $this->getJson("/api/v1/trains/90001/fare?{$query}")
            ->assertOk()
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.total_fare', 3165)
            ->assertJsonPath('data.breakdown.base_fare', 1820)
            ->assertJsonPath('data.breakdown.dynamic_fare', 728);
    }

    public function test_seat_and_fare_queries_are_validated(): void
    {
        $this->getJson('/api/v1/trains/90001/seats?from=TAAA&to=TAAA&date=2026-11-09&class=3A')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/seats?from=TAAA&to=TCCC&date=2026-11-09&class=XX')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/fare?from=TAAA&to=TCCC&date=09-11-2026&class=SL')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/fare?from=TAAA&to=TCCC&date=2026-11-09&class=SL&quota=ZZ')->assertStatus(422);
        $this->getJson('/api/v1/trains/99999/fare?from=TAAA&to=TCCC&date=2026-11-09&class=SL')->assertNotFound();
    }

    public function test_disruptions_list_summary_and_per_train(): void
    {
        $list = $this->fixture('exceptions');
        $list['data']['trains'][0]['trainNumber'] = '90001';
        $this->fake(['trains/exceptions/summary*' => $this->fixture('exceptions-summary'), 'trains/exceptions*' => $list]);

        $this->getJson('/api/v1/disruptions/summary')
            ->assertOk()
            ->assertJsonPath('data.total', 178)
            ->assertJsonPath('data.rescheduled', 90);

        $this->getJson('/api/v1/disruptions')
            ->assertOk()
            ->assertJsonPath('data.summary.cancelled', 46)
            ->assertJsonPath('data.trains.0.primary_type', 'CANCELLED')
            ->assertJsonPath('data.trains.0.in_dataset', true)
            ->assertJsonPath('data.trains.1.in_dataset', false)
            ->assertJsonCount(6, 'data.trains');

        $this->getJson('/api/v1/trains/90001/disruptions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', '90001');
        // Per-train lookups reuse the cached list.
        Http::assertSentCount(2);

        $this->getJson('/api/v1/disruptions?type=bogus')->assertStatus(422);
    }

    public function test_station_board_adds_the_live_board_when_available(): void
    {
        $this->fake(['stations/TAAA/live*' => $this->fixture('station-live')]);

        $this->getJson('/api/v1/stations/TAAA/live')
            ->assertOk()
            ->assertJsonPath('meta.live_available', true)
            ->assertJsonPath('meta.live.provider.key', 'railradar')
            ->assertJsonPath('data.live.trains.0.live.state', 'at-station')
            ->assertJsonPath('data.live.trains.0.live.delay_minutes', 18)
            ->assertJsonPath('data.live.trains.0.live.expected_departure', '2026-11-02T11:48:00+05:30')
            ->assertJsonStructure(['data' => ['scheduled']]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'hours=4'));
    }

    public function test_station_board_without_provider_keeps_the_timetable(): void
    {
        config(['railverse.providers.railradar.enabled' => false]);
        Http::fake();

        $this->getJson('/api/v1/stations/TAAA/live')
            ->assertOk()
            ->assertJsonPath('meta.live_available', false)
            ->assertJsonPath('meta.live.status', 'disabled')
            ->assertJsonPath('data.live', null);
        Http::assertNothingSent();
    }

    public function test_trains_between_from_the_current_timetable(): void
    {
        $this->fake(['trains/between/TAAA/TCCC*' => $this->fixture('between-live')]);

        $this->getJson('/api/v1/routes/between/current?from=taaa&to=tccc&live=1')
            ->assertOk()
            ->assertJsonPath('data.trains.0.departs', '16:55')
            ->assertJsonPath('data.trains.0.arrival_day', 2)
            ->assertJsonPath('data.trains.0.live.type', 'not-running');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'live=true'));

        $this->getJson('/api/v1/routes/between/current?from=TAAA&to=TAAA')->assertStatus(422);
    }

    public function test_provider_search_flags_what_has_a_railverse_page(): void
    {
        $body = $this->fixture('search-trains');
        $body['data'][] = [...$body['data'][0], 'number' => '90001'];
        $this->fake(['lookup/search/trains*' => $body, 'lookup/search/stations*' => $this->fixture('search-stations')]);

        $this->getJson('/api/v1/lookup?kind=trains&q=test')
            ->assertOk()
            ->assertJsonPath('data.0.in_dataset', false)
            ->assertJsonPath('data.1.number', '90001')
            ->assertJsonPath('data.1.in_dataset', true);
        $this->getJson('/api/v1/lookup?kind=stations&q=test&limit=5')->assertOk()->assertJsonPath('data.0.in_dataset', true);
        $this->getJson('/api/v1/lookup?kind=pnr&q=test')->assertStatus(422);
    }

    public function test_pnr_is_posted_validated_never_cached_and_never_logged(): void
    {
        $this->fake(['pnr/9000000001' => [
            'success' => true,
            'data' => [
                'pnrNumber' => '9000000001',
                'train' => ['number' => '90001', 'name' => 'Test Express', 'source' => ['code' => 'TAAA', 'name' => 'Test A'], 'destination' => ['code' => 'TCCC', 'name' => 'Test C'],
                    'boardingPoint' => ['code' => 'TAAA', 'name' => 'Test A'], 'reservationUpto' => ['code' => 'TCCC', 'name' => 'Test C']],
                'journey' => ['date' => '2026-11-09', 'class' => '3A', 'quota' => 'GN', 'bookingFare' => '1000'],
                'charting' => ['isPrepared' => false, 'status' => 'Chart Not Prepared'],
                'passengers' => [['passengerNumber' => 1, 'bookingStatus' => 'WL 5', 'currentStatus' => 'CNF', 'coach' => 'B1', 'berthNumber' => 7,
                    'berthCode' => 'LB', 'isConfirmed' => true, 'isRAC' => false, 'isWaitlisted' => false, 'isCancelled' => false]],
            ],
        ]]);

        $this->getJson('/api/v1/pnr/9000000001')->assertNotFound(); // no GET route: a PNR never goes in a URL
        $this->postJson('/api/v1/pnr', ['pnr' => '12345'])->assertStatus(422);

        foreach ([1, 2] as $_) {
            $this->postJson('/api/v1/pnr', ['pnr' => '900 000 0001'])
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('meta.verified_mapping', false)
                ->assertJsonPath('data.passengers.0.current_status', 'CNF')
                ->assertJsonPath('data.passengers.0.berth', 7)
                ->assertJsonPath('data.chart.prepared', false);
        }
        Http::assertSentCount(2); // never served from cache

        $logged = ProviderSyncLog::query()->pluck('endpoint')->all();
        $this->assertSame(['pnr.status', 'pnr.status'], $logged);
        $this->assertStringNotContainsString('9000000001', json_encode(ProviderSyncLog::query()->get()));
        $cached = (fn () => $this->storage)->call(Cache::getStore()); // ArrayStore contents
        $this->assertStringNotContainsString('9000000001', json_encode(array_keys($cached)).json_encode($cached));
    }

    public function test_pnr_is_rate_limited_per_visitor(): void
    {
        $this->fake(['pnr/*' => Http::response(['success' => false], 404)]);
        config(['railverse.rate_limits.pnr' => 2]);

        $this->postJson('/api/v1/pnr', ['pnr' => '9000000001'])->assertOk()->assertJsonPath('meta.status', 'not_found');
        $this->postJson('/api/v1/pnr', ['pnr' => '9000000001'])->assertOk();
        $this->postJson('/api/v1/pnr', ['pnr' => '9000000001'])->assertStatus(429);
    }

    public function test_disabled_provider_answers_without_calling_anything(): void
    {
        config(['railverse.providers.railradar.enabled' => false]);
        Http::fake();

        $this->getJson('/api/v1/trains/90001/punctuality')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.status', 'disabled');
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')->assertOk()->assertJsonPath('data.running_days_verified', false);
        Http::assertNothingSent();
    }

    public function test_not_found_is_remembered_and_failures_open_the_circuit(): void
    {
        $this->fake([
            'trains/90001/delay*' => Http::response(['success' => false, 'error' => ['code' => 'NOT_FOUND']], 404),
            'trains/90001/coaches*' => Http::response('oops', 500),
        ]);
        $this->getJson('/api/v1/trains/90001/punctuality')->assertOk()->assertJsonPath('meta.status', 'not_found');
        $this->getJson('/api/v1/trains/90001/punctuality')->assertOk()->assertJsonPath('meta.status', 'not_found');
        Http::assertSentCount(1);

        // Server errors: unavailable, counted as failures until the circuit opens (no further calls).
        config(['railverse.providers.failure_threshold' => 2]);
        foreach (range(1, 3) as $_) {
            $this->getJson('/api/v1/trains/90001/coaches')->assertOk()->assertJsonPath('meta.status', 'unavailable');
        }
        Http::assertSentCount(3); // 1 delay + 2 coaches before the circuit opened
        $this->assertSame(2, RailwayProvider::query()->where('key', 'railradar')->value('failure_count'));
    }

    public function test_rate_limit_from_the_provider_pauses_calls(): void
    {
        $this->fake(['trains/90001/delay*' => Http::response(['success' => false], 429, ['Retry-After' => '30'])]);

        $this->getJson('/api/v1/trains/90001/punctuality')->assertOk()->assertJsonPath('meta.status', 'unavailable');
        $this->getJson('/api/v1/trains/90001/fare?from=TAAA&to=TCCC&date=2026-11-09&class=SL')->assertOk()->assertJsonPath('meta.status', 'unavailable');
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has('provider:railradar:paused'));
    }

    public function test_every_documented_endpoint_has_a_client_method(): void
    {
        $this->fake(['*' => ['success' => true, 'data' => []]]);
        $client = app(RailRadarClient::class);
        $calls = [
            fn () => $client->planJourney(['stops' => [['station' => 'TAAA'], ['station' => 'TCCC']]]),
            fn () => $client->journeyOverlay([['train' => '90001', 'station' => 'TBBB']]),
            fn () => $client->trainDetails('90001'),
            fn () => $client->liveStatus('90001', ['date' => '2026-10-31']),
            fn () => $client->routeGeometry('90001'),
            fn () => $client->delayReport('90001'),
            fn () => $client->coaches('90001'),
            fn () => $client->stationCoaches('90001', 'TBBB'),
            fn () => $client->seats('90001', ['source' => 'TAAA', 'destination' => 'TCCC', 'journeyDate' => '2026-11-09', 'classCode' => '3A']),
            fn () => $client->fare('90001', ['source' => 'TAAA', 'destination' => 'TCCC', 'journeyDate' => '2026-11-09', 'classCode' => '3A']),
            fn () => $client->exceptions(),
            fn () => $client->exceptionsSummary(),
            fn () => $client->trainsBetween('TAAA', 'TCCC'),
            fn () => $client->pnrStatus('9000000001'),
            fn () => $client->pnrPrediction('9000000001'),
            fn () => $client->stationBoard('TAAA'),
            fn () => $client->stationLiveBoard('TAAA'),
            fn () => $client->searchStations('test'),
            fn () => $client->searchTrains('test'),
            ...array_map(fn ($r) => fn () => $client->lookup($r), RailRadarClient::LOOKUPS),
            ...array_map(fn ($r) => fn () => $client->legacy($r), RailRadarClient::LEGACY),
            fn () => $client->legacy('trains/90001'),
        ];
        $this->assertCount(38, $calls);
        foreach ($calls as $call) {
            $this->assertTrue($call()->ok());
        }
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/journeys/overlay') && $r['pairs'][0]['station'] === 'TBBB');
        $this->expectException(\InvalidArgumentException::class);
        $client->lookup('../../admin');
    }
}
