<?php

namespace Tests\Feature;

use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatasetImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_fixture_dataset_idempotently(): void
    {
        $path = base_path('tests/Fixtures/datameet');

        $this->artisan('railverse:dataset:import', ['--path' => $path])->assertSuccessful();
        $this->artisan('railverse:dataset:import', ['--path' => $path])->assertSuccessful();

        // Placeholder XX- code skipped; TFD created from the schedule without coordinates.
        $this->assertSame(['TFA', 'TFB', 'TFD'], Station::query()->orderBy('code')->pluck('code')->all());
        $this->assertSame('TFB', Station::query()->where('code', 'TFB')->value('name'), '"None" name falls back to code');
        $this->assertNull(Station::query()->where('code', 'TFD')->value('latitude'));

        $train = Train::query()->where('train_number', '90901')->with('stops.station')->first();
        $this->assertSame(['2A', '3A', 'SL'], $train->classes);
        $this->assertSame(120, $train->duration_minutes);
        $this->assertSame(['TFA', 'TFB', 'TFD'], $train->stops->pluck('station.code')->all(), 'stops ordered by time');
        $this->assertSame(5, $train->stops[1]->halt_minutes);
        $this->assertSame('datameet-2016', $train->data_source);

        $this->assertTrue(Train::query()->where('train_number', '90903')->exists(), 'schedule-only train created');
        $this->assertSame(5, TrainRoute::query()->count());
    }
}
