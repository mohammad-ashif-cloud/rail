<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class StationAndRouteApiTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    public function test_station_search_by_code_and_name(): void
    {
        $this->makeLine();

        $this->getJson('/api/v1/stations/search?q=tbbb')->assertOk()->assertJsonPath('data.0.code', 'TBBB');
        $this->getJson('/api/v1/stations/search?q=Test Station TC')->assertOk()->assertJsonPath('data.0.code', 'TCCC');
    }

    public function test_station_show_counts_only_halting_trains(): void
    {
        $this->makeLine('90001');
        $this->makeTrain('90003', [['TPAS', 21.5, 76.5, null, '09:00:00'], ['TZZZ', 23, 78, '10:00:00', null]]);

        $this->getJson('/api/v1/stations/TPAS')
            ->assertOk()
            ->assertJsonPath('data.code', 'TPAS')
            ->assertJsonPath('data.has_coordinates', true)
            // 90001 only passes through TPAS; 90003 originates there.
            ->assertJsonPath('data.trains_calling', 1);
    }

    public function test_missing_station_returns_404(): void
    {
        $this->getJson('/api/v1/stations/NOPE')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_board_shows_scheduled_halts_in_window_and_states_live_is_unavailable(): void
    {
        $this->makeLine('90001');
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:45:00', 'Asia/Kolkata'));

        $this->getJson('/api/v1/stations/TBBB/live?hours=2')
            ->assertOk()
            ->assertJsonPath('meta.live_available', false)
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.window.from', '10:45')
            ->assertJsonCount(1, 'data.scheduled')
            ->assertJsonPath('data.scheduled.0.train_number', '90001')
            ->assertJsonPath('data.scheduled.0.scheduled_arrival', '11:00');

        // Pass-through point: no passenger board entries.
        $this->getJson('/api/v1/stations/TPAS/live?hours=3&from=10:00')->assertOk()->assertJsonCount(0, 'data.scheduled');
    }

    public function test_board_validates_hours(): void
    {
        $this->makeLine();
        $this->getJson('/api/v1/stations/TBBB/live?hours=48')->assertStatus(422);
    }

    public function test_trains_between_respects_direction_and_halts(): void
    {
        $this->makeLine('90001');

        $this->getJson('/api/v1/routes/between?from=taaa&to=tccc')
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.train_number', '90001')
            ->assertJsonPath('data.0.departs', '10:00')
            ->assertJsonPath('data.0.arrives', '12:10')
            ->assertJsonPath('data.0.duration_minutes', 130)
            ->assertJsonPath('data.0.stops_between', 1);

        $this->getJson('/api/v1/routes/between?from=TCCC&to=TAAA')->assertOk()->assertJsonPath('meta.count', 0);
        // Cannot board at a pass-through point.
        $this->getJson('/api/v1/routes/between?from=TPAS&to=TCCC')->assertOk()->assertJsonPath('meta.count', 0);
    }

    public function test_trains_between_validation_and_missing_station(): void
    {
        $this->makeLine();
        $this->getJson('/api/v1/routes/between?from=TAAA&to=TAAA')->assertStatus(422);
        $this->getJson('/api/v1/routes/between?from=TAAA')->assertStatus(422);
        $this->getJson('/api/v1/routes/between?from=TAAA&to=NOPE')->assertNotFound();
    }

    public function test_route_by_id_returns_stops_and_geometry(): void
    {
        $this->makeLine('90001');
        $this->getJson('/api/v1/routes/90001')
            ->assertOk()
            ->assertJsonPath('data.id', '90001')
            ->assertJsonCount(4, 'data.stops')
            ->assertJsonPath('data.geometry.properties.stops.0.straight_line_km_from_origin', 0);
    }
}
