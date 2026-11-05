<?php

namespace Tests\Feature;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Routes\Services\RouteOverlapService;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainLiveStatus;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * Nearby trains on a route. Synthetic network: a north-south line TA..TF along longitude 75,
 * stations 0.2 degrees (about 22 km) apart, total about 111 km.
 */
class NearbyTrainsTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    private const LINE = [['TA', 20.0], ['TB', 20.2], ['TC', 20.4], ['TD', 20.6], ['TE', 20.8], ['TF', 21.0]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        // Selected train 90001 is between TB (dep 10:22) and TC (arr 10:45) per its timetable.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:40:00', 'Asia/Kolkata'));
    }

    /**
     * Train along (part of) the line. $times: code => [arrival, departure]. Codes not on the line get a
     * position 1 degree east (off the route).
     */
    private function train(string $number, array $times): Train
    {
        $lat = array_column(self::LINE, 1, 0);
        $stops = [];
        foreach ($times as $code => [$arr, $dep]) {
            $stops[] = [$code, $lat[$code] ?? 20.5, isset($lat[$code]) ? 75.0 : 76.0, $arr, $dep];
        }

        return $this->makeTrain($number, $stops, ['name' => "Test Train {$number}"]);
    }

    private function selected(): Train
    {
        return $this->train('90001', [
            'TA' => [null, '10:00:00'], 'TB' => ['10:20:00', '10:22:00'], 'TC' => ['10:45:00', '10:47:00'],
            'TD' => ['11:10:00', '11:12:00'], 'TE' => ['11:35:00', '11:37:00'], 'TF' => ['12:00:00', null],
        ]);
    }

    private function observe(Train $train, string $last, string $next, float $lat, string $type = 'estimated', string $date = '2026-10-31', int $minutesAgo = 5, string $provider = 'railradar', bool $reported = true): void
    {
        $journey = TrainJourney::query()->create(['train_id' => $train->id, 'journey_date' => $date, 'running_status' => RunningStatus::Running]);
        TrainLiveStatus::query()->create([
            'journey_id' => $journey->id,
            'provider_id' => RailwayProvider::query()->where('key', $provider)->value('id'),
            'latitude' => $lat,
            'longitude' => 75.0,
            'location_type' => LocationType::from($type),
            'last_station_id' => Station::query()->where('code', $last)->value('id'),
            'last_station_reported' => $reported,
            'next_station_id' => Station::query()->where('code', $next)->value('id'),
            'last_reported_at' => CarbonImmutable::now()->subMinutes($minutesAgo),
        ]);
    }

    private function nearby(string $query = 'date=2026-10-31')
    {
        return $this->getJson("/api/v1/trains/90001/nearby-trains?{$query}")->assertOk();
    }

    /** @return array<string, array<string, mixed>> */
    private function byNumber($response): array
    {
        return collect($response->json('nearby_trains'))->keyBy('number')->all();
    }

    public function test_classifies_ahead_behind_opposite_and_unknown_by_route_progress(): void
    {
        $this->selected();
        $ahead = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        $behind = $this->train('90003', ['TA' => [null, '10:35:00'], 'TC' => ['11:10:00', '11:12:00'], 'TE' => ['11:40:00', '11:42:00'], 'TF' => ['12:00:00', null]]);
        $opposite = $this->train('90004', ['TF' => [null, '10:00:00'], 'TD' => ['10:30:00', '10:32:00'], 'TB' => ['11:00:00', '11:02:00'], 'TA' => ['11:20:00', null]]);
        // Shares the line but runs at night: no observation and no timetable position now.
        $this->train('90005', ['TA' => [null, '02:00:00'], 'TC' => ['02:40:00', '02:42:00'], 'TE' => ['03:10:00', '03:12:00'], 'TF' => ['03:30:00', null]]);

        $this->observe($ahead, 'TD', 'TE', 20.7);                      // ~78 km
        $this->observe($behind, 'TA', 'TC', 20.0);                     // 0 km
        $this->observe($opposite, 'TE', 'TD', 20.75);                  // ~83 km, moving south

        $response = $this->nearby();
        $trains = $this->byNumber($response);

        $response->assertJsonPath('meta.status', 'ok')
            ->assertJsonPath('selected_train.direction', 'forward')
            ->assertJsonPath('selected_train.position.source', 'scheduled');
        $this->assertSame('ahead', $trains['90002']['relative_position']);
        $this->assertSame('same', $trains['90002']['direction']);
        $this->assertSame('estimated', $trains['90002']['position']['source']);
        $this->assertSame('RailRadar API', $trains['90002']['position']['provider']);
        $this->assertNotNull($trains['90002']['position']['updated_at']);
        $this->assertSame('behind', $trains['90003']['relative_position']);
        $this->assertSame('opposite', $trains['90004']['relative_position']);
        $this->assertSame('opposite', $trains['90004']['direction']);
        $this->assertTrue($trains['90004']['approaching']);
        $this->assertSame('unknown', $trains['90005']['relative_position']);
        $this->assertSame('no_position', $trains['90005']['unknown_reason']);
        $this->assertNull($trains['90005']['position']);
        // Selected position is a timetable projection: no distance is claimed against provider positions.
        $this->assertNull($trains['90002']['distance_from_selected_km']);
        $this->assertSame('mixed', $trains['90002']['comparison_basis']);
        $this->assertArrayNotHasKey('90001', $trains);
    }

    public function test_timetable_only_positions_are_labelled_and_never_given_a_distance(): void
    {
        $this->selected();
        // At TD (halt 10:35-10:45) per its timetable at 10:40.
        $this->train('90006', ['TA' => [null, '09:30:00'], 'TB' => ['09:50:00', '09:52:00'], 'TC' => ['10:10:00', '10:12:00'],
            'TD' => ['10:35:00', '10:45:00'], 'TE' => ['11:05:00', '11:07:00'], 'TF' => ['11:30:00', null]]);

        $t = $this->byNumber($this->nearby())['90006'];

        $this->assertSame('ahead', $t['relative_position']);
        $this->assertSame('scheduled', $t['position']['source']);
        $this->assertSame('Timetable projection', $t['position']['label']);
        $this->assertNull($t['position']['updated_at']);
        $this->assertSame('timetable', $t['comparison_basis']);
        $this->assertNull($t['distance_from_selected_km']);
        $this->assertTrue($t['position']['at_station']);
        $this->assertSame(0.0, (float) $t['position']['uncertainty_km']);
    }

    public function test_distance_is_given_only_when_both_positions_come_from_the_provider(): void
    {
        $selected = $this->selected();
        // The selected train itself was reported at TB, estimated halfway to TC (~33 km).
        $this->observe($selected, 'TB', 'TC', 20.3);
        $estimated = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        $this->observe($estimated, 'TD', 'TE', 20.7);
        $this->train('90006', ['TA' => [null, '09:30:00'], 'TB' => ['09:50:00', '09:52:00'], 'TC' => ['10:10:00', '10:12:00'],
            'TD' => ['10:35:00', '10:45:00'], 'TE' => ['11:05:00', '11:07:00'], 'TF' => ['11:30:00', null]]);

        $response = $this->nearby();
        $trains = $this->byNumber($response);

        $response->assertJsonPath('selected_train.position.basis', 'reported')
            ->assertJsonPath('meta.position_accuracy', 'mixed');
        $this->assertSame('provider', $trains['90002']['comparison_basis']);
        $this->assertEqualsWithDelta(44.5, $trains['90002']['distance_from_selected_km'], 1.0);
        $this->assertSame('mixed', $trains['90006']['comparison_basis']);
        $this->assertNull($trains['90006']['distance_from_selected_km']);
    }

    public function test_demo_observations_are_timetable_projections(): void
    {
        $this->selected();
        $other = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        $this->observe($other, 'TD', 'TE', 20.7, 'scheduled', provider: 'demo');

        $t = $this->byNumber($this->nearby())['90002'];
        $this->assertTrue($t['position']['is_demo']);
        $this->assertSame('scheduled', $t['position']['source']);
        $this->assertSame('DEMO timetable projection', $t['position']['label']);
    }

    public function test_route_overlap_rules(): void
    {
        $selected = $this->selected();
        $this->train('90007', ['TZA' => [null, '10:00:00'], 'TZB' => ['11:00:00', null]]);                   // no common station
        $this->train('90008', ['TQA' => [null, '10:00:00'], 'TC' => ['10:30:00', '10:32:00'], 'TQB' => ['11:00:00', null]]); // one
        // Shares TA-TB-TC, leaves the line for two stations, rejoins for TD-TE-TF: two shared segments.
        $this->train('90009', ['TA' => [null, '08:00:00'], 'TB' => ['08:20:00', '08:22:00'], 'TC' => ['08:40:00', '08:42:00'],
            'TXA' => ['09:00:00', '09:02:00'], 'TXB' => ['09:20:00', '09:22:00'],
            'TD' => ['09:40:00', '09:42:00'], 'TE' => ['10:00:00', '10:02:00'], 'TF' => ['10:20:00', null]]);
        // Two stations only: below the minimum run length.
        $this->train('90010', ['TA' => [null, '10:00:00'], 'TB' => ['10:20:00', null]]);

        $overlaps = collect(app(RouteOverlapService::class)->compute($selected))
            ->keyBy(fn ($o) => Train::find($o['train_id'])->train_number);

        $this->assertSame(['90009'], $overlaps->keys()->map(fn ($k) => (string) $k)->all());
        $this->assertCount(2, $overlaps['90009']['runs']);
        $this->assertSame('same', $overlaps['90009']['direction']);
        $this->assertEqualsWithDelta(88.9, $overlaps['90009']['shared_km'], 0.5);

        $this->nearby()->assertJsonPath('nearby_trains.0.shared_route.segments', 2)
            ->assertJsonPath('nearby_trains.0.number', '90009')
            ->assertJsonCount(1, 'nearby_trains');
    }

    public function test_only_journeys_in_progress_are_compared(): void
    {
        $this->selected();
        $other = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        $this->observe($other, 'TD', 'TE', 20.7);

        $this->nearby('date=2026-11-05')->assertJsonPath('meta.status', 'not_current')->assertJsonCount(0, 'nearby_trains');
        $this->nearby('date=2026-10-20')->assertJsonPath('meta.status', 'not_current')->assertJsonCount(0, 'nearby_trains');

        // An observation older than the stale threshold is not used as a current position.
        TrainLiveStatus::query()->update(['last_reported_at' => CarbonImmutable::now()->subHours(2)]);
        $t = $this->byNumber($this->nearby('date=2026-10-31&limit=21'))['90002'];
        $this->assertNotSame('estimated', $t['position']['source'] ?? null);
    }

    public function test_midnight_crossing_journeys_started_yesterday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:40:00', 'Asia/Kolkata'));
        $this->makeTrain('90001', [
            ['TA', 20.0, 75.0, null, '23:30:00', 1], ['TB', 20.2, 75.0, '23:50:00', '23:52:00', 1], ['TC', 20.4, 75.0, '00:15:00', '00:17:00', 2],
            ['TD', 20.6, 75.0, '00:40:00', '00:42:00', 2], ['TE', 20.8, 75.0, '01:05:00', '01:07:00', 2], ['TF', 21.0, 75.0, '01:30:00', null, 2],
        ]);
        // Same direction, also started yesterday; at TE per its timetable now.
        $this->makeTrain('90011', [
            ['TA', 20.0, 75.0, null, '23:00:00', 1], ['TC', 20.4, 75.0, '23:40:00', '23:42:00', 1],
            ['TE', 20.8, 75.0, '00:30:00', '00:50:00', 2], ['TF', 21.0, 75.0, '01:10:00', null, 2],
        ]);

        $response = $this->nearby('date=2026-10-31');
        $t = $this->byNumber($response)['90011'];

        $response->assertJsonPath('meta.status', 'ok');
        $this->assertSame('2026-10-31', $t['journey_date']);
        $this->assertSame('ahead', $t['relative_position']);
        $this->assertSame('TE', $t['position']['last_station']['code']);
    }

    public function test_duplicates_bounds_and_selected_exclusion(): void
    {
        $this->selected();
        $other = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        // Two observations (today's journey and yesterday's, both still flagged running): one entry, newest wins.
        $this->observe($other, 'TB', 'TC', 20.3, date: '2026-10-30', minutesAgo: 20);
        $this->observe($other, 'TD', 'TE', 20.7, minutesAgo: 2);
        foreach (range(12, 19) as $n) {
            $this->train("900{$n}", ['TA' => [null, '02:00:00'], 'TC' => ['02:40:00', '02:42:00'], 'TE' => ['03:10:00', '03:12:00'], 'TF' => ['03:30:00', null]]);
        }

        $response = $this->nearby('date=2026-10-31&limit=5');
        $numbers = array_column($response->json('nearby_trains'), 'number');

        $this->assertCount(5, $numbers);
        $this->assertSame(count($numbers), count(array_unique($numbers)));
        $this->assertNotContains('90001', $numbers);
        $this->assertSame('90002', $numbers[0]); // placed trains first
        $this->assertSame('2026-10-31', $response->json('nearby_trains.0.journey_date'));
        $response->assertJsonPath('meta.matching_trains', 9)->assertJsonPath('meta.limit', 5);

        $this->getJson('/api/v1/trains/90001/nearby-trains?limit=500')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/nearby-trains?direction=sideways')->assertStatus(422);
    }

    public function test_missing_coordinates_do_not_produce_positions(): void
    {
        $this->makeTrain('90001', [
            ['TA', 20.0, 75.0, null, '10:00:00'], ['TB', null, null, '10:20:00', '10:22:00'], ['TC', 20.4, 75.0, '10:45:00', '10:47:00'],
            ['TD', 20.6, 75.0, '11:10:00', '11:12:00'], ['TF', 21.0, 75.0, '12:00:00', null],
        ]);
        $other = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TD' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        // Observed without coordinates: never placed from that observation.
        $journey = TrainJourney::query()->create(['train_id' => $other->id, 'journey_date' => '2026-10-31', 'running_status' => RunningStatus::Running]);
        TrainLiveStatus::query()->create(['journey_id' => $journey->id, 'provider_id' => RailwayProvider::query()->where('key', 'railradar')->value('id'),
            'location_type' => LocationType::Unknown, 'last_reported_at' => CarbonImmutable::now()]);

        $t = $this->byNumber($this->nearby())['90002'];
        $this->assertNotSame('unknown', $t['position']['source'] ?? 'none');
        $this->assertNotSame('estimated', $t['position']['source'] ?? null);
    }

    public function test_confirmed_cancellations_are_left_out_and_no_provider_call_is_made_per_train(): void
    {
        $this->selected();
        $cancelled = $this->train('90002', ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
        $this->observe($cancelled, 'TD', 'TE', 20.7);
        $this->train('90006', ['TA' => [null, '09:30:00'], 'TB' => ['09:50:00', '09:52:00'], 'TC' => ['10:10:00', '10:12:00'],
            'TD' => ['10:35:00', '10:45:00'], 'TE' => ['11:05:00', '11:07:00'], 'TF' => ['11:30:00', null]]);

        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        Http::fake([
            'api.railradar.in/v1/trains/exceptions*' => Http::response(['success' => true, 'data' => [
                'summary' => ['total' => 1],
                'trains' => [['trainNumber' => '90002', 'startDate' => '2026-10-31', 'primaryType' => 'CANCELLED', 'status' => 'cancelled', 'exceptions' => [['type' => 'CANCELLED']]]],
            ]]),
            'api.railradar.in/*' => Http::response(['success' => false], 404),
        ]);

        DB::enableQueryLog();
        $numbers = array_column($this->nearby()->json('nearby_trains'), 'number');
        $queries = count(DB::getQueryLog());

        $this->assertNotContains('90002', $numbers);
        $this->assertContains('90006', $numbers);
        // Requests: the selected train's live status, its running days, and the shared exceptions list. None per candidate.
        $urls = Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame(1, count(array_filter($urls, fn ($u) => str_ends_with($u, '/live'))));
        $this->assertSame([], array_values(array_filter($urls, fn ($u) => str_contains($u, '90002') || str_contains($u, '90006'))));
        $this->assertLessThan(40, $queries);
    }

    public function test_queries_do_not_grow_with_candidates_and_overlap_is_cached(): void
    {
        $this->selected();
        foreach (range(20, 29) as $n) {
            $t = $this->train("900{$n}", ['TA' => [null, '09:30:00'], 'TC' => ['10:00:00', '10:02:00'], 'TE' => ['10:40:00', '10:42:00'], 'TF' => ['11:00:00', null]]);
            $this->observe($t, 'TD', 'TE', 20.7);
        }

        DB::enableQueryLog();
        $this->nearby('date=2026-10-31&limit=10');
        $first = DB::getQueryLog();
        DB::flushQueryLog();
        // Different limit: no response cache hit, but the overlap analysis is cached.
        $this->nearby('date=2026-10-31&limit=9');
        $second = DB::getQueryLog();

        $this->assertLessThan(35, count($first));
        $overlapQuery = fn ($log) => count(array_filter($log, fn ($q) => str_contains($q['query'], 'inner join "trains"') && str_contains($q['query'], '"train_routes"."station_id" in')));
        $this->assertSame(1, $overlapQuery($first));
        $this->assertSame(0, $overlapQuery($second));
    }
}
