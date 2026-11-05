<?php

namespace Tests\Feature;

use App\Domain\Crowd\Models\CrowdSample;
use App\Domain\Crowd\Services\CrowdSampleService;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class CrowdPositionsTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    private Train $train;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedProviders();
        // 10:30 IST: by the timetable the train is halfway between TAAA (10:00) and TBBB (11:00), near 20.5, 75.5.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 10:30:00', 'Asia/Kolkata'));
        $this->train = $this->makeLine('90001');
    }

    private function share(array $overrides = [], string $date = '2026-10-31')
    {
        return $this->postJson('/api/v1/trains/90001/crowd-samples', [
            'date' => $date,
            'token' => 'test-token-aaaaaaaaaaaa',
            'latitude' => 20.5,
            'longitude' => 75.5,
            'accuracy' => 20,
            'speed' => 25,
            'recorded_at' => CarbonImmutable::now()->getTimestampMs(),
            ...$overrides,
        ]);
    }

    public function test_a_point_on_the_route_is_accepted_and_stored_anonymously(): void
    {
        $this->share()->assertStatus(202)->assertJsonPath('data.accepted', true);

        $sample = CrowdSample::query()->sole();
        $this->assertNotSame('test-token-aaaaaaaaaaaa', $sample->contributor);
        $this->assertSame(90, $sample->speed_kmh);
        // No IP address, account or device identifier is ever stored.
        $columns = Schema::getColumnListing('crowd_samples');
        foreach (['ip', 'ip_address', 'user_id', 'device_id', 'token'] as $column) {
            $this->assertNotContains($column, $columns);
        }
    }

    public function test_implausible_points_are_rejected_with_a_reason(): void
    {
        $this->share(['latitude' => 25.0, 'longitude' => 80.0])->assertJsonPath('data.reason', 'off_route');
        // Near TCCC, which the timetable reaches at 12:10: another train, not this one at 10:30.
        $this->share(['latitude' => 22.0, 'longitude' => 77.0])->assertJsonPath('data.reason', 'ahead_of_timetable');
        $this->share(['simulated' => true])->assertJsonPath('data.reason', 'simulated_location');
        $this->share(['recorded_at' => CarbonImmutable::now()->subMinutes(10)->getTimestampMs()])->assertJsonPath('data.reason', 'stale_fix');
        $this->share(['accuracy' => 500])->assertJsonPath('data.reason', 'inaccurate_fix');
        $this->share([], '2026-11-03')->assertJsonPath('data.reason', 'journey_not_running');
        $this->share(['token' => 'short'])->assertStatus(422);
        $this->share(['latitude' => 51.5, 'longitude' => -0.1])->assertStatus(422);

        $this->assertSame(0, CrowdSample::query()->count());
    }

    public function test_one_phone_is_rate_limited_and_cannot_jump_along_the_route(): void
    {
        $this->share()->assertJsonPath('data.accepted', true);
        $this->share()->assertJsonPath('data.reason', 'too_frequent');

        $this->travel(30)->seconds();
        // About 100 km further on in 30 seconds.
        $this->share(['latitude' => 21.15, 'longitude' => 76.15, 'recorded_at' => CarbonImmutable::now()->getTimestampMs()])
            ->assertJsonPath('data.reason', 'implausible_speed');
        $this->share(['latitude' => 20.51, 'longitude' => 75.51, 'recorded_at' => CarbonImmutable::now()->getTimestampMs()])
            ->assertJsonPath('data.accepted', true);
    }

    public function test_live_status_shows_the_passenger_position_labelled_as_such(): void
    {
        $this->share();

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.location.type', 'reported')
            ->assertJsonPath('data.location.basis', 'passengers')
            ->assertJsonPath('data.location.contributors', 1)
            ->assertJsonPath('data.location.label', "Reported by 1 passenger's phone")
            ->assertJsonPath('data.location.latitude', 20.5)
            // Nothing is derived from passenger GPS: no delay, no provider.
            ->assertJsonPath('data.delay_minutes', null)
            ->assertJsonPath('data.provider', null);
    }

    public function test_the_median_phone_sets_the_position(): void
    {
        foreach ([['a', 20.42, 75.42], ['b', 20.5, 75.5], ['c', 20.58, 75.58]] as [$t, $lat, $lng]) {
            $this->share(['token' => "test-token-{$t}{$t}{$t}{$t}{$t}{$t}{$t}{$t}", 'latitude' => $lat, 'longitude' => $lng])->assertJsonPath('data.accepted', true);
        }

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertJsonPath('data.location.contributors', 3)
            ->assertJsonPath('data.location.label', "Reported by 3 passengers' phones")
            ->assertJsonPath('data.location.latitude', 20.5);
    }

    public function test_a_newer_provider_report_wins_over_passengers(): void
    {
        $this->share(['recorded_at' => CarbonImmutable::now()->subMinute()->getTimestampMs()]);
        app(JourneyRecorder::class)->record(
            $this->train,
            new ProviderLiveStatus(trainNumber: '90001', journeyDate: '2026-10-31', reportedAt: CarbonImmutable::now(), runningStatus: RunningStatus::Running, locationType: LocationType::Reported, latitude: 20.45, longitude: 75.45),
            RailwayProvider::query()->where('key', 'railradar')->first(),
            app(ProviderManager::class)->adapter('railradar'),
        );

        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')
            ->assertJsonPath('data.location.latitude', 20.45)
            ->assertJsonMissingPath('data.location.basis');
    }

    public function test_radar_lists_trains_only_passengers_report(): void
    {
        $this->share();

        $row = collect($this->getJson('/api/v1/radar/trains')->assertOk()->json('data'))->firstWhere('train_number', '90001');
        $this->assertSame('passengers', $row['position_basis']);
        $this->assertSame(1, $row['passenger_count']);
        $this->assertSame('reported', $row['location_type']);
        $this->assertNull($row['delay_minutes']);
        $this->assertNull($row['provider_name']);
    }

    public function test_raw_points_are_deleted_after_an_hour_and_stop_counting_after_five_minutes(): void
    {
        $this->share();
        $this->travel(6)->minutes();
        $this->getJson('/api/v1/trains/90001/live?date=2026-10-31')->assertJsonMissingPath('data.location.basis');

        $this->travel(55)->minutes();
        $this->assertSame(1, app(CrowdSampleService::class)->prune());
        $this->assertSame(0, CrowdSample::query()->count());
    }
}
