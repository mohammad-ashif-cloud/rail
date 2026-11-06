<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Import\CellImporter;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCellFixtures;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class CellLocationApiTest extends TestCase
{
    use BuildsCellFixtures, BuildsRailwayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opencellid.enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->cleanUpExportFiles();
        parent::tearDown();
    }

    public function test_endpoints_answer_503_while_the_integration_is_disabled(): void
    {
        config(['opencellid.enabled' => false]);

        $this->getJson('/api/v1/cell-locations/statistics')->assertStatus(503)->assertJsonPath('error.code', 'cell_data_disabled');
        $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6&longitude=77.2')->assertStatus(503);
    }

    public function test_viewport_search_returns_stored_cells_with_attribution(): void
    {
        $inside = $this->makeCell(['latitude' => 28.62, 'longitude' => 77.21, 'unit' => 7]);
        $this->makeCell(['latitude' => 28.90, 'longitude' => 77.50]);

        $response = $this->getJson('/api/v1/cell-locations?bbox=77.1,28.5,77.3,28.7')->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inside->id)
            ->assertJsonPath('data.0.radio_type', 'LTE')
            ->assertJsonPath('data.0.mcc', 404)
            ->assertJsonPath('data.0.mnc', 99)
            ->assertJsonPath('data.0.operator', null)
            ->assertJsonPath('data.0.area_code_type', 'TAC')
            ->assertJsonPath('data.0.unit', 7)
            ->assertJsonPath('data.0.unit_type', 'PCI')
            ->assertJsonPath('data.0.location_basis', 'estimated')
            ->assertJsonPath('data.0.quality', 'high')
            ->assertJsonPath('data.0.source_updated_at', '2026-10-01T00:00:00Z')
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('meta.truncated', false)
            ->assertJsonPath('meta.source', 'opencellid')
            ->assertJsonPath('meta.attribution.text', 'Cell tower data from OpenCellID, licensed under CC BY-SA 4.0.')
            ->assertJsonPath('meta.attribution.licence_url', 'https://creativecommons.org/licenses/by-sa/4.0/');
        $this->assertStringContainsString('not necessarily a mast position', $response->json('meta.notice'));
        $this->assertStringContainsString('rel="license"', $response->headers->get('Link'));
    }

    public function test_results_are_bounded_and_best_supported_first(): void
    {
        $this->makeCell(['sample_count' => 2]);
        $best = $this->makeCell(['sample_count' => 90]);
        $this->makeCell(['sample_count' => null]);

        $this->getJson('/api/v1/cell-locations?bbox=77,28,77.5,29&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $best->id)
            ->assertJsonPath('meta.truncated', true);
        $this->getJson('/api/v1/cell-locations?limit=5000')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/cell-locations?bbox=1,2,3')->assertStatus(422);
    }

    public function test_radio_operator_quality_and_identifier_filters(): void
    {
        $lte = $this->makeCell(['radio_type' => 'LTE', 'mnc' => 99]);
        $nr = $this->makeCell(['radio_type' => 'NR', 'mnc' => 98, 'quality' => CellQuality::Low->value]);
        $gsm = $this->makeCell(['radio_type' => 'GSM', 'mnc' => 99, 'quality' => CellQuality::Medium->value]);

        $ids = fn (string $query) => collect($this->getJson("/api/v1/cell-locations?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$lte->id, $nr->id], $ids('radio=lte,NR'));
        $this->assertSame([$lte->id, $gsm->id], $ids('mcc=404&mnc=99'));
        $this->assertSame([$nr->id], $ids('mnc=98'));
        $this->assertSame([$nr->id, $gsm->id], $ids('quality=low,medium'));
        $this->assertSame([$gsm->id], $ids("cell_id={$gsm->cell_id}"));
        $this->getJson('/api/v1/cell-locations?radio=WIFI')->assertStatus(422);
    }

    public function test_corridor_search_uses_the_train_route(): void
    {
        $this->makeTrain('90011', [
            ['TDLA', 28.60, 77.10, null, '10:00:00'],
            ['TDLB', 28.80, 77.10, '10:30:00', null],
        ]);
        $near = $this->makeCell(['latitude' => 28.70, 'longitude' => 77.105]);  // ~0.5 km from the line
        $this->makeCell(['latitude' => 28.70, 'longitude' => 77.20]);           // ~10 km away

        $this->getJson('/api/v1/cell-locations?train=90011&corridor_km=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.corridor_km', 2);
        $this->getJson('/api/v1/cell-locations?train=99999&corridor_km=2')->assertNotFound();
        $this->getJson('/api/v1/cell-locations?train=90011')->assertStatus(422);
    }

    public function test_nearby_filters_by_radius_and_sorts_by_distance(): void
    {
        // Centre: 28.6139, 77.2090. One degree of latitude is about 111 km.
        $at1km = $this->makeCell(['latitude' => 28.6229, 'longitude' => 77.2090]);
        $at3km = $this->makeCell(['latitude' => 28.6409, 'longitude' => 77.2090, 'radio_type' => 'GSM']);
        $this->makeCell(['latitude' => 28.6589, 'longitude' => 77.2090]); // ~5 km
        $this->makeCell(['latitude' => 28.6139, 'longitude' => 77.2600]); // ~5 km east

        $response = $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6139&longitude=77.2090&radius_km=4')->assertOk();

        $this->assertSame([$at1km->id, $at3km->id], array_column($response->json('data'), 'id'));
        $this->assertEqualsWithDelta(1.0, $response->json('data.0.distance_km'), 0.02);
        $this->assertEqualsWithDelta(3.0, $response->json('data.1.distance_km'), 0.02);
        $response->assertJsonPath('meta.radius_km', 4)->assertJsonPath('meta.count', 2);

        $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6139&longitude=77.2090&radius_km=4&radio=GSM')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $at3km->id);
        $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6139&longitude=77.2090&radius_km=4&limit=1')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $at1km->id);
    }

    public function test_nearby_validates_its_input(): void
    {
        $this->getJson('/api/v1/cell-locations/nearby?longitude=77.2')->assertStatus(422)->assertJsonValidationErrors('latitude', 'error.details');
        $this->getJson('/api/v1/cell-locations/nearby?latitude=91&longitude=77.2')->assertStatus(422);
        $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6&longitude=77.2&radius_km=500')->assertStatus(422);
        $this->getJson('/api/v1/cell-locations/nearby?latitude=28.6&longitude=77.2&limit=0')->assertStatus(422);
    }

    public function test_show_returns_one_cell_or_404(): void
    {
        $cell = $this->makeCell();

        $this->getJson("/api/v1/cell-locations/{$cell->id}")->assertOk()->assertJsonPath('data.cell_id', $cell->cell_id)->assertJsonPath('meta.attribution.licence', 'CC BY-SA 4.0');
        $this->getJson('/api/v1/cell-locations/999999')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_statistics_operators_technologies_and_coverage(): void
    {
        $this->makeCell(['radio_type' => 'LTE', 'sample_count' => 12, 'estimated_range_m' => 800, 'latitude' => 28.01, 'longitude' => 76.41]);
        $this->makeCell(['radio_type' => 'LTE', 'sample_count' => 1, 'estimated_range_m' => 20000, 'quality' => 'low', 'latitude' => 28.02, 'longitude' => 76.42]);
        $this->makeCell(['radio_type' => 'GSM', 'mnc' => 98, 'sample_count' => null, 'estimated_range_m' => null, 'quality' => 'unknown',
            'source_updated_at' => null, 'latitude' => 29.19, 'longitude' => 77.79]);
        $this->makeCell(['region_code' => 'other-region']);

        $stats = $this->getJson('/api/v1/cell-locations/statistics')->assertOk()->json('data');
        $this->assertSame(3, $stats['total_cells']);
        $this->assertSame([['radio_type' => 'LTE', 'count' => 2], ['radio_type' => 'GSM', 'count' => 1]], $stats['by_radio']);
        $this->assertSame(['high' => 1, 'low' => 1, 'unknown' => 1], $stats['by_quality']);
        $this->assertSame(['1' => 1, '2-4' => 0, '5-9' => 0, '10-49' => 1, '50+' => 0, 'unknown' => 1], $stats['by_sample_count']);
        $this->assertSame(1, $stats['by_estimated_range_m']['501-1000']);
        $this->assertSame(1, $stats['by_estimated_range_m']['10000+']);
        $this->assertSame(2, $stats['freshness']['updated_within']['6_months']);
        $this->assertSame(1, $stats['freshness']['updated_within']['unknown']);
        $this->assertSame(0, $stats['outside_region']);
        $this->assertSame('delhi-ncr', $stats['region']['code']);

        $this->getJson('/api/v1/cell-locations/operators')->assertOk()
            ->assertJsonPath('data', [
                ['mcc' => 404, 'mnc' => 98, 'operator' => null, 'count' => 1],
                ['mcc' => 404, 'mnc' => 99, 'operator' => null, 'count' => 2],
            ]);
        $this->getJson('/api/v1/cell-locations/technologies')->assertOk()->assertJsonPath('data.0', ['radio_type' => 'LTE', 'count' => 2]);

        $coverage = $this->getJson('/api/v1/cell-locations/coverage')->assertOk()->json('data');
        $this->assertSame(24 * 28, $coverage['squares_total']);
        $this->assertSame(2, $coverage['squares_with_cells']);
        $this->assertEquals(['row' => 0, 'col' => 0, 'min_lat' => 28.0, 'min_lng' => 76.4, 'count' => 2], $coverage['squares'][0]);
        $this->assertSame(['row' => 23, 'col' => 27], array_intersect_key($coverage['squares'][1], ['row' => 0, 'col' => 0]));
        $this->getJson('/api/v1/cell-locations/statistics?region=atlantis')->assertStatus(422);
    }

    public function test_operator_names_need_a_verified_reference(): void
    {
        $this->makeCell(['mnc' => 99]);
        $this->makeCell(['mnc' => 98]);
        config(['opencellid.operators' => [
            '404-99' => ['name' => 'Test Operator', 'reference' => 'https://example.test/numbering-plan'],
            '404-98' => ['name' => 'Unverified Test Operator'],
        ]]);

        $data = collect($this->getJson('/api/v1/cell-locations/operators')->json('data'))->keyBy('mnc');

        $this->assertSame('Test Operator', $data[99]['operator']['name']);
        $this->assertNull($data[98]['operator']);
    }

    public function test_statistics_report_quality_figures_from_the_last_import(): void
    {
        Storage::fake('local');
        $path = $this->exportFile([
            $this->cellRow(['cell' => '900001']),
            $this->cellRow(['cell' => '900001']),
            $this->cellRow(['cell' => '900002', 'lat' => '']),
            $this->cellRow(['cell' => '900003', 'lat' => '12.9']),
        ]);
        app(CellImporter::class)->import($path, app(RegionRegistry::class)->default());

        $last = $this->getJson('/api/v1/cell-locations/statistics')->json('data.last_import');

        $this->assertEquals(75.0, $last['valid_row_percent']);
        $this->assertEquals(75.0, $last['valid_coordinate_percent']);
        $this->assertEquals(50.0, $last['duplicate_percent']);
        $this->assertSame(1, $last['out_of_region_rows']);
    }

    public function test_responses_are_cached_until_an_import_finishes(): void
    {
        Storage::fake('local');
        $this->makeCell(['cell_id' => 900001]);
        $this->getJson('/api/v1/cell-locations/statistics')->assertJsonPath('data.total_cells', 1);

        // A row written behind the API's back is not visible while the cached answer lives...
        DB::table('cell_locations')->insert([...$this->makeCell(['cell_id' => 900002])->getAttributes(), 'id' => null, 'cell_id' => 900003]);
        $this->getJson('/api/v1/cell-locations/statistics')->assertJsonPath('data.total_cells', 1);

        // ...and a completed import invalidates every cached response.
        app(CellImporter::class)->import($this->exportFile([$this->cellRow(['cell' => '900004'])]), app(RegionRegistry::class)->default());
        $this->getJson('/api/v1/cell-locations/statistics')->assertJsonPath('data.total_cells', 4);
    }

    public function test_cell_endpoints_are_rate_limited_per_visitor(): void
    {
        config(['railverse.rate_limits.cells' => 2]);

        $this->getJson('/api/v1/cell-locations/technologies')->assertOk();
        $this->getJson('/api/v1/cell-locations/technologies')->assertOk();
        $this->getJson('/api/v1/cell-locations/technologies')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_viewport_queries_use_the_position_index(): void
    {
        $sql = CellLocation::query()->withinBox(28.5, 77.1, 28.7, 77.3)->toRawSql();

        $plan = collect(DB::select("EXPLAIN QUERY PLAN {$sql}"))->pluck('detail')->implode(' ');

        $this->assertStringContainsString('cell_locations_position_index', $plan);
    }

    public function test_import_status_is_for_administrators_only(): void
    {
        CellDatasetImport::query()->create([
            'source' => 'opencellid', 'region_code' => 'delhi-ncr', 'mode' => 'full', 'original_filename' => 'test.csv',
            'file_checksum' => str_repeat('a', 64), 'status' => 'completed', 'completed_at' => now(), 'inserted_rows' => 3,
        ]);

        $this->getJson('/api/v1/admin/cell-imports')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/admin/cell-imports')->assertForbidden();

        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        $this->getJson('/api/v1/admin/cell-imports')->assertOk()
            ->assertJsonPath('data.0.file_checksum', str_repeat('a', 64))
            ->assertJsonPath('data.0.inserted_rows', 3)
            ->assertJsonPath('meta.last_successful_import_id', CellDatasetImport::query()->value('id'));
        $this->getJson('/api/v1/admin/cell-imports/'.CellDatasetImport::query()->value('id').'/errors')->assertOk()->assertJsonPath('meta.stored', 0);
    }

    public function test_registration_cannot_make_an_administrator(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Test User', 'email' => 'test-admin@example.test', 'password' => 'Test-password-123',
            'password_confirmation' => 'Test-password-123', 'adult_confirmed' => true, 'is_admin' => true,
        ]);

        $this->assertFalse((bool) User::query()->where('email', 'test-admin@example.test')->value('is_admin'));
    }
}
