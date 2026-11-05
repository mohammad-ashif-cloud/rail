<?php

namespace Tests\Feature;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Stations\Models\Station;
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

    /**
     * @param  array<string, mixed>  $train  Train attributes.
     * @param  array<string, mixed>  $live  Extra live status columns; `next_station_code` resolves to the station id.
     */
    private function liveStatus(string $number, string $provider, LocationType $type, CarbonImmutable $at, array $train = [], array $live = []): void
    {
        $model = $this->makeTrain($number, [['TR'.substr($number, -2).'A', 20, 75, null, '10:00:00'], ['TR'.substr($number, -2).'B', 21, 76, '11:00:00', null]], $train);
        $journey = TrainJourney::query()->create(['train_id' => $model->id, 'journey_date' => '2026-10-31', 'running_status' => 'running']);
        if (isset($live['next_station_code'])) {
            $live['next_station_id'] = Station::query()->where('code', $live['next_station_code'])->value('id');
            unset($live['next_station_code']);
        }
        TrainLiveStatus::query()->create([
            'journey_id' => $journey->id,
            'provider_id' => RailwayProvider::query()->where('key', $provider)->value('id'),
            'latitude' => 20.5, 'longitude' => 75.5,
            'location_type' => $type,
            'last_reported_at' => $at,
            ...$live,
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

    public function test_trains_carry_category_and_next_station_only_when_reported(): void
    {
        $now = CarbonImmutable::now();
        $this->liveStatus('90021', 'railradar', LocationType::Estimated, $now->subMinutes(2), ['train_type' => 'Raj'], [
            'next_station_code' => 'TR21B', 'next_scheduled_arrival' => $now->addMinutes(30), 'delay_minutes' => 12,
        ]);
        $this->liveStatus('90022', 'railradar', LocationType::Reported, $now->subMinutes(2), ['train_type' => null, 'name' => 'Test Local']);
        $this->liveStatus('90023', 'demo', LocationType::Scheduled, $now->subMinute(), ['train_type' => 'SF'], [
            'next_station_code' => 'TR23B', 'next_scheduled_arrival' => $now->addMinutes(30), 'delay_minutes' => 5,
        ]);

        $rows = collect($this->getJson('/api/v1/radar/trains')->assertOk()->json('data'))->keyBy('train_number');

        $this->assertSame('rajdhani', $rows['90021']['category']);
        $this->assertSame('dataset_type', $rows['90021']['category_basis']);
        // Category and position reliability stay separate.
        $this->assertSame('estimated', $rows['90021']['location_type']);
        $this->assertSame('Test Station TR21B', $rows['90021']['next_station_name']);
        $this->assertSame('RailRadar API', $rows['90021']['provider_name']);
        $expected = CarbonImmutable::parse($rows['90021']['next_scheduled_arrival'])->addMinutes(12);
        $this->assertTrue($expected->equalTo(CarbonImmutable::parse($rows['90021']['next_expected_arrival'])));

        $this->assertSame('unknown', $rows['90022']['category']);
        $this->assertSame('none', $rows['90022']['category_basis']);
        $this->assertNull($rows['90022']['next_station_code']);
        $this->assertNull($rows['90022']['next_scheduled_arrival']);
        $this->assertNull($rows['90022']['next_expected_arrival']);

        // Demo data never gets an expected arrival, even with a delay.
        $this->assertSame('superfast', $rows['90023']['category']);
        $this->assertNotNull($rows['90023']['next_scheduled_arrival']);
        $this->assertNull($rows['90023']['next_expected_arrival']);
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
