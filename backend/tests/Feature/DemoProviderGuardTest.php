<?php

namespace Tests\Feature;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Tracking\Models\TrainLiveStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * The development-only demo provider never stands in for, or overwrites, a real provider.
 */
class DemoProviderGuardTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        $this->travelTo(CarbonImmutable::parse('2026-10-31 11:16:00', 'Asia/Kolkata'));
        $this->makeLine('90001');
        config(['railverse.providers.demo.enabled' => true]);
    }

    private function enableRailRadar(array|int $live): void
    {
        config(['railverse.providers.railradar.enabled' => true, 'railverse.providers.railradar.api_key' => 'k']);
        Http::fake([
            'api.railradar.in/v1/trains/90001/live*' => is_int($live) ? Http::response(['success' => false], $live) : Http::response($live),
            'api.railradar.in/*' => Http::response(['success' => false], 404),
        ]);
    }

    public function test_demo_does_not_fill_in_when_railradar_has_no_observation(): void
    {
        // Configured, but nothing observed for this train right now.
        $this->enableRailRadar(['success' => true, 'data' => ['trainNumber' => '90001', 'status' => 'running', 'trackingMode' => 'none',
            'lastUpdatedAt' => CarbonImmutable::now()->toIso8601String()]]);

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.timeline_basis', 'timetable');

        $this->assertSame(0, TrainLiveStatus::query()->count());
    }

    public function test_demo_never_overwrites_a_railradar_observation(): void
    {
        $this->enableRailRadar(json_decode(file_get_contents(base_path('tests/Fixtures/railradar/live-running.json')), true));
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')->assertOk()->assertJsonPath('data.provider.key', 'railradar');

        // The scheduled demo refresh runs for the same journey: the RailRadar observation stays.
        $this->artisan('railverse:demo:refresh')->assertSuccessful();

        $stored = TrainLiveStatus::query()->with('provider')->sole();
        $this->assertSame('railradar', $stored->provider->key);
        $this->assertTrue($stored->last_station_reported);
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.timeline_basis', 'reported')
            ->assertJsonPath('data.provider.is_demo', false);
    }

    public function test_demo_still_works_without_a_real_provider(): void
    {
        // RailRadar disabled: the demo provider exercises the pipeline as before (labelled DEMO).
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.provider.key', 'demo')
            ->assertJsonPath('data.provider.is_demo', true);

        $this->assertSame(RailwayProvider::query()->where('key', 'demo')->value('id'), TrainLiveStatus::query()->value('provider_id'));
    }

    public function test_stored_demo_data_is_not_shown_once_a_real_provider_is_configured(): void
    {
        // Demo row stored earlier (e.g. by demo:refresh for the radar).
        $this->artisan('railverse:demo:refresh')->assertSuccessful();
        $this->assertSame(1, TrainLiveStatus::query()->count());

        $this->enableRailRadar(404);
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.timeline_basis', 'timetable')
            ->assertJsonPath('data.location.type', 'scheduled');
    }
}
