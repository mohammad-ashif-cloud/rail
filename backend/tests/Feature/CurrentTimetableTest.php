<?php

namespace Tests\Feature;

use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * Train pages use RailRadar's current timetable when available, else the open dataset (about 2016).
 * The dataset line 90001: TAAA 10:00 -> TBBB 11:00/11:10 -> TPAS 11:40 -> TCCC 12:10.
 */
class CurrentTimetableTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:50:00', 'Asia/Kolkata'));
        $this->makeLine('90001');
    }

    /** Current timetable: departs 30 min later, a new station TNEW (not in our data) instead of TPAS, arrives after midnight. */
    private function current(array $override = []): array
    {
        $stop = fn (int $seq, string $code, ?string $arr, ?string $dep, int $day, float $km, ?float $lat = null, ?float $lng = null) => array_filter([
            'sequence' => $seq,
            'station' => array_filter(['code' => $code, 'name' => "Test Current {$code}", 'lat' => $lat, 'lng' => $lng], fn ($v) => $v !== null),
            'arrival' => $arr, 'arrivalDay' => $arr ? $day : null,
            'departure' => $dep, 'departureDay' => $dep ? $day : null,
            'distance' => $km, 'isHalt' => true, 'platform' => '1',
        ], fn ($v) => $v !== null);

        return ['success' => true, 'data' => [
            'train' => ['number' => '90001', 'name' => 'Test Express', 'runDays' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']],
            'route' => $override ?: [
                $stop(1, 'TAAA', null, '10:30', 1, 0),
                $stop(2, 'TBBB', '11:40', '11:50', 1, 40),
                $stop(3, 'TNEW', '22:30', '22:32', 1, 60, 21.6, 76.6),
                $stop(4, 'TCCC', '00:20', null, 2, 85),
            ],
        ]];
    }

    private function fake(array|false $details): void
    {
        Http::fake([
            'api.railradar.in/v1/trains/90001?*' => $details === false ? Http::response(['success' => false], 404) : Http::response($details),
            'api.railradar.in/*' => Http::response(['success' => false], 404),
        ]);
    }

    public function test_route_uses_the_current_timetable_and_says_so(): void
    {
        $this->fake($this->current());

        $this->getJson('/api/v1/trains/90001/route')
            ->assertOk()
            ->assertJsonPath('data.timetable.source', 'railradar')
            ->assertJsonPath('data.timetable.label', 'Current timetable from RailRadar')
            ->assertJsonCount(4, 'data.stops')
            ->assertJsonPath('data.stops.0.departure_time', '10:30')
            ->assertJsonPath('data.stops.0.arrival_time', null)
            ->assertJsonPath('data.stops.1.halt_minutes', 10)
            ->assertJsonPath('data.stops.1.distance_km', 40)
            // Known station: provider's current name, our coordinates.
            ->assertJsonPath('data.stops.1.station.name', 'Test Current TBBB')
            ->assertJsonPath('data.stops.1.station.latitude', 21)
            // A station that is not in our data keeps the provider's code and coordinates.
            ->assertJsonPath('data.stops.2.station.code', 'TNEW')
            ->assertJsonPath('data.stops.2.station.latitude', 21.6)
            ->assertJsonPath('data.stops.3.day', 2)
            ->assertJsonPath('data.stops.3.departure_time', null);
    }

    public function test_live_status_uses_current_times_across_midnight(): void
    {
        $this->fake($this->current());

        // 10:50: per the current timetable, between TAAA (dep 10:30) and TBBB (arr 11:40); per 2016 it would be at TBBB.
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.timetable_source', 'railradar')
            ->assertJsonPath('data.stops.0.scheduled_departure', '2026-10-31T10:30:00+05:30')
            ->assertJsonPath('data.stops.3.scheduled_arrival', '2026-11-01T00:20:00+05:30')
            ->assertJsonPath('data.stops.0.state', 'current')
            ->assertJsonPath('data.segment.to', 'TBBB')
            ->assertJsonPath('data.next_station.code', 'TBBB')
            ->assertJsonPath('data.next_station.schedule_source', 'provider')
            ->assertJsonPath('data.next_station.scheduled_arrival', '2026-10-31T11:40:00+05:30');
    }

    public function test_falls_back_to_the_dataset_when_the_provider_has_no_timetable(): void
    {
        $this->fake(false);

        $this->getJson('/api/v1/trains/90001/route')
            ->assertOk()
            ->assertJsonPath('data.timetable.source', 'dataset')
            ->assertJsonPath('data.timetable.label', 'Open dataset timetable (about 2016)')
            ->assertJsonPath('data.stops.0.departure_time', '10:00');
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.timetable_source', 'dataset')
            ->assertJsonPath('data.stops.0.scheduled_departure', '2026-10-31T10:00:00+05:30');
    }

    public function test_an_unusable_current_timetable_is_not_half_used(): void
    {
        // One stop without a station code: the whole route falls back to the dataset, never a mix.
        $details = $this->current();
        unset($details['data']['route'][2]['station']['code']);
        $this->fake($details);

        $this->getJson('/api/v1/trains/90001/route')
            ->assertOk()
            ->assertJsonPath('data.timetable.source', 'dataset')
            ->assertJsonCount(4, 'data.stops')
            ->assertJsonPath('data.stops.2.station.code', 'TPAS');
    }

    public function test_disabled_provider_uses_the_dataset_without_calls(): void
    {
        config(['railverse.providers.railradar.enabled' => false]);
        Http::fake();

        $this->getJson('/api/v1/trains/90001/route')->assertOk()->assertJsonPath('data.timetable.source', 'dataset');
        Http::assertNothingSent();
    }

    public function test_nearby_trains_work_with_stations_missing_from_our_data(): void
    {
        $this->fake($this->current());

        $this->getJson('/api/v1/trains/90001/nearby-trains?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('meta.status', 'ok');
    }

    public function test_train_details_follow_the_current_timetable_when_the_terminus_moved(): void
    {
        // Since 2016 the train was cut back: it now ends at TEND (not in our data) instead of TCCC.
        $details = $this->current();
        $details['data']['route'][3]['station'] = ['code' => 'TEND', 'name' => 'Test End Terminal', 'lat' => 21.9, 'lng' => 76.9];
        $details['data']['train'] += ['classes' => ['SL', '3A'], 'returnTrain' => '90002'];
        $this->fake($details);

        foreach (['/api/v1/trains/90001/route' => 'data.train', '/api/v1/trains/90001' => 'data'] as $url => $path) {
            $this->getJson($url)
                ->assertOk()
                ->assertJsonPath("{$path}.source.code", 'TAAA')
                ->assertJsonPath("{$path}.destination.code", 'TEND')
                ->assertJsonPath("{$path}.destination.name", 'Test End Terminal')
                ->assertJsonPath("{$path}.departure_time", '10:30')
                ->assertJsonPath("{$path}.arrival_time", '00:20')
                ->assertJsonPath("{$path}.distance_km", 85)
                ->assertJsonPath("{$path}.duration_minutes", 830)
                ->assertJsonPath("{$path}.classes", ['SL', '3A'])
                ->assertJsonPath("{$path}.return_train_number", '90002');
        }

        // Nothing is written: the stored train still has its 2016 terminus.
        $this->assertSame('TCCC', Train::query()->where('train_number', '90001')->first()->destinationStation->code);
    }
}
