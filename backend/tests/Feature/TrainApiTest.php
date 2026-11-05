<?php

namespace Tests\Feature;

use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class TrainApiTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
    }

    public function test_search_requires_a_query(): void
    {
        $this->getJson('/api/v1/trains/search')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['q']]]);
    }

    public function test_search_rejects_short_and_unsafe_queries(): void
    {
        $this->getJson('/api/v1/trains/search?q=a')->assertStatus(422);
        $this->getJson('/api/v1/trains/search?q='.urlencode('<script>'))->assertStatus(422);
        $this->getJson('/api/v1/trains/search?q=ab&per_page=500')->assertStatus(422);
    }

    public function test_search_ranks_exact_number_first_and_paginates(): void
    {
        $this->makeLine('90001');
        $this->makeTrain('90010', [['TXA', 20, 75, null, '08:00:00'], ['TXB', 21, 76, '09:00:00', null]], ['name' => 'Test 90001 Connector']);

        $this->getJson('/api/v1/trains/search?q=90001')
            ->assertOk()
            ->assertJsonPath('data.0.train_number', '90001')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_search_returns_empty_list_when_nothing_matches(): void
    {
        $this->getJson('/api/v1/trains/search?q=nothing here')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_missing_train_returns_404_envelope(): void
    {
        $this->getJson('/api/v1/trains/99999')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found')
            ->assertJsonPath('error.message', 'Train 99999 was not found.');
    }

    public function test_show_and_route(): void
    {
        $this->makeLine('90001');

        $this->getJson('/api/v1/trains/90001')
            ->assertOk()
            ->assertJsonPath('data.train_number', '90001')
            ->assertJsonPath('data.source.code', 'TAAA')
            ->assertJsonPath('data.data_source', 'test-fixture');

        $this->getJson('/api/v1/trains/90001/route')
            ->assertOk()
            ->assertJsonCount(4, 'data.stops')
            ->assertJsonPath('data.stops.2.is_halt', false)
            ->assertJsonPath('data.stops.1.is_halt', true)
            ->assertJsonPath('data.geometry.geometry.type', 'LineString')
            ->assertJsonCount(4, 'data.geometry.geometry.coordinates');
    }

    public function test_live_without_provider_returns_labelled_timetable_projection(): void
    {
        $this->makeLine('90001');
        // 10:30 IST on the journey date: between TAAA (dep 10:00) and TBBB (arr 11:00).
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata'));

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.location.type', 'scheduled')
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.delay_minutes', null)
            ->assertJsonPath('data.speed_kmh', null)
            ->assertJsonPath('data.freshness.state', 'not_applicable')
            ->assertJsonPath('data.running_status', 'running')
            ->assertJsonPath('data.last_station.code', 'TAAA')
            ->assertJsonPath('data.next_station.code', 'TBBB')
            ->assertJsonPath('data.next_station.expected_arrival', null)
            ->assertJsonPath('data.location.latitude', 20.5)
            ->assertJsonPath('data.running_days_verified', false);
    }

    public function test_live_reports_unknown_when_stations_lack_coordinates(): void
    {
        $this->makeTrain('90002', [['TNA', null, null, null, '10:00:00'], ['TNB', null, null, '12:00:00', null]]);
        $this->travelTo(CarbonImmutable::parse('2026-10-31 11:00:00', 'Asia/Kolkata'));

        $this->getJson('/api/v1/trains/90002/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.location.type', 'unknown')
            ->assertJsonPath('data.location.latitude', null);
    }

    public function test_live_validates_journey_date(): void
    {
        $this->makeLine('90001');

        $this->getJson('/api/v1/trains/90001/live?date=not-a-date')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/live?date=2026-02-30')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/live?date=31-10-2026')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/live?date=1999-12-31')->assertStatus(422);
        $this->getJson('/api/v1/trains/90001/live?date=2100-01-01')->assertStatus(422);
    }

    public function test_live_accepts_past_and_future_dates_without_a_clock_based_window(): void
    {
        $this->makeLine('90001');
        $today = RailwayClock::today();

        $this->getJson('/api/v1/trains/90001/live?date='.$today->subDays(30)->format('Y-m-d'))
            ->assertOk()->assertJsonPath('data.phase', 'past');
        $this->getJson('/api/v1/trains/90001/live?date='.$today->addDays(60)->format('Y-m-d'))
            ->assertOk()->assertJsonPath('data.phase', 'future');
    }
}
