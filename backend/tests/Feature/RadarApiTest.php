<?php

namespace Tests\Feature;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Models\TrainLiveStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class RadarApiTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
    }

    private function liveStatus(string $number, string $provider, LocationType $type, CarbonImmutable $at): void
    {
        $train = $this->makeTrain($number, [['TR'.substr($number, -2).'A', 20, 75, null, '10:00:00'], ['TR'.substr($number, -2).'B', 21, 76, '11:00:00', null]]);
        $journey = TrainJourney::query()->create(['train_id' => $train->id, 'journey_date' => '2026-10-31', 'running_status' => 'running']);
        TrainLiveStatus::query()->create([
            'journey_id' => $journey->id,
            'provider_id' => RailwayProvider::query()->where('key', $provider)->value('id'),
            'latitude' => 20.5, 'longitude' => 75.5,
            'location_type' => $type,
            'last_reported_at' => $at,
        ]);
    }

    public function test_overview_reports_real_counts_and_provider_state(): void
    {
        $this->makeLine();

        $this->getJson('/api/v1/radar/overview')
            ->assertOk()
            ->assertJsonPath('data.network.stations', 4)
            ->assertJsonPath('data.network.trains', 1)
            ->assertJsonPath('data.network.scheduled_stops', 4)
            ->assertJsonPath('data.live_provider_available', false)
            ->assertJsonPath('data.tracked_journeys.reported', 0)
            ->assertJsonPath('data.providers.0.key', 'railradar')
            ->assertJsonPath('data.providers.0.is_configured', false);
    }

    public function test_trains_lists_only_recent_provider_positions_and_flags_demo(): void
    {
        $now = CarbonImmutable::now();
        $this->liveStatus('90011', 'railradar', LocationType::Reported, $now->subMinutes(2));
        $this->liveStatus('90012', 'demo', LocationType::Scheduled, $now->subMinute());
        $this->liveStatus('90013', 'railradar', LocationType::Reported, $now->subHours(5));

        $response = $this->getJson('/api/v1/radar/trains')->assertOk();

        $response->assertJsonPath('meta.count', 2)->assertJsonPath('meta.has_demo_data', true);
        $rows = collect($response->json('data'))->keyBy('train_number');
        $this->assertFalse($rows['90011']['is_demo']);
        $this->assertSame('fresh', $rows['90011']['freshness']['state']);
        $this->assertTrue($rows['90012']['is_demo']);
        $this->assertSame('scheduled', $rows['90012']['location_type']);
        $this->assertArrayNotHasKey('90013', $rows->all());
    }

    public function test_trains_is_empty_without_any_provider_data(): void
    {
        $this->makeLine();
        $this->getJson('/api/v1/radar/trains')->assertOk()->assertJsonPath('meta.count', 0)->assertJsonPath('meta.has_demo_data', false);
    }

    public function test_network_returns_stations_and_deduplicated_edges(): void
    {
        $this->makeLine('90001');
        $this->makeTrain('90002', [['TCCC', 22, 77, null, '13:00:00'], ['TPAS', 21.5, 76.5, '13:30:00', null]]);

        $data = $this->getJson('/api/v1/radar/network')->assertOk()->json('data');

        $this->assertCount(4, $data['stations']);
        // A-B, B-PAS, PAS-C (C-PAS from 90002 merges with PAS-C).
        $this->assertCount(3, $data['edges']);
        $this->assertSame(2, max(array_column($data['edges'], 2)));
        $this->assertNotEmpty($data['notes']);
    }
}
