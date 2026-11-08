<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Api\AreaCollector;
use App\Domain\CellNetwork\Api\TileStatusReclassifier;
use App\Domain\CellNetwork\Enums\TileStatus;
use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Tile verification states (TileStatus) and the migration that split the legacy `completed`. Fake API only. */
class CellTileStatesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $dataset = [];

    private ?int $countOverride = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-08 09:00:00', 'UTC'));
        config([
            'opencellid.enabled' => true,
            'opencellid.api.key' => 'test-key-not-real-0006',
            'opencellid.regions.test-one' => ['name' => 'Test One', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.21]],
        ]);
        Http::fake(fn (Request $r) => $this->serve($r));
    }

    private function cell(int $i): array
    {
        return ['lat' => 28.6013 + ($i % 7) * 0.0011, 'lon' => 77.2017 + ($i % 5) * 0.0013, 'mcc' => 404, 'mnc' => 99, 'lac' => 9001,
            'cellid' => 900000 + $i, 'averageSignalStrength' => 0, 'range' => 1000, 'samples' => 1, 'changeable' => 1, 'radio' => 'LTE'];
    }

    private function cells(int $n): array
    {
        return array_map(fn ($i) => $this->cell($i), range(1, $n));
    }

    private function serve(Request $request)
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        [$minLat, $minLng, $maxLat, $maxLng] = array_map('floatval', explode(',', $q['BBOX']));
        $inBox = array_values(array_filter($this->dataset, fn ($c) => $c['lat'] >= $minLat && $c['lat'] <= $maxLat && $c['lon'] >= $minLng && $c['lon'] <= $maxLng));
        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), 'getInAreaSize')) {
            return Http::response(['count' => $this->countOverride ?? count($inBox)]);
        }
        $page = array_slice($inBox, (int) ($q['offset'] ?? 0), (int) $q['limit']);

        return Http::response(['count' => count($page), 'cells' => array_map(fn ($c) => [...$c, 'lat' => round($c['lat'], 2), 'lon' => round($c['lon'], 2)], $page)]);
    }

    private function collect(bool $resume = false)
    {
        return app(AreaCollector::class)->run(app(RegionRegistry::class)->get('test-one'), [], 2.0, null, null, $resume, false, false);
    }

    private function tile(): CellApiTile
    {
        return CellApiTile::query()->whereNull('parent_id')->sole();
    }

    private function sizeRequests(): int
    {
        return CellApiRequest::query()->where('endpoint', '/cell/getInAreaSize')->count();
    }

    // --- states at collection time ---------------------------------------------------------------------------------

    public function test_an_exact_count_match_is_the_only_verified_state(): void
    {
        $this->dataset = $this->cells(60);

        $report = $this->collect();

        $tile = $this->tile();
        $this->assertSame([CellApiTile::VERIFIED, 60, 60], [$tile->status, $tile->expected_count, $tile->unique_cells]);
        $this->assertTrue($tile->statusEnum()->isIndependentlyVerified());
        $this->assertNotNull($tile->completed_at);
        $this->assertNull($tile->gap_cells);
        $this->assertNull($tile->excess_cells);
        $this->assertSame([1, 0], [$report->tilesVerified, $report->tilesUnverified]);
    }

    public function test_a_terminal_short_first_page_is_complete_but_unverified(): void
    {
        $this->dataset = $this->cells(12);

        $report = $this->collect();

        $tile = $this->tile();
        $this->assertSame([CellApiTile::UNVERIFIED, null, 12], [$tile->status, $tile->expected_count, $tile->unique_cells]);
        $this->assertFalse($tile->statusEnum()->isIndependentlyVerified());
        $this->assertTrue($tile->statusEnum()->isComplete());
        $this->assertSame(0, $this->sizeRequests());
        $this->assertSame([0, 1], [$report->tilesVerified, $report->tilesUnverified]);
    }

    public function test_a_one_cell_shortfall_within_tolerance_is_recorded_as_a_tolerance_gap(): void
    {
        $this->dataset = $this->cells(60);
        $this->countOverride = 61;

        $report = $this->collect();

        $tile = $this->tile();
        $this->assertSame([CellApiTile::TOLERANCE_GAP, 61, 60, 1, 1.64], [$tile->status, $tile->expected_count, $tile->unique_cells, $tile->gap_cells, $tile->gap_percent]);
        $this->assertNotNull($tile->gap_recorded_at);
        $this->assertNotNull($tile->completed_at);
        $this->assertStringContainsString('Not an exact match', $tile->last_error);
        $this->assertFalse($tile->statusEnum()->isIndependentlyVerified());
        $this->assertSame([1, 1, 0], [$report->tilesToleranceGap, $report->toleranceGapCells, $report->tilesVerified]);
    }

    public function test_more_records_than_counted_are_all_kept_as_a_count_excess(): void
    {
        $this->dataset = $this->cells(60);
        $this->countOverride = 58;

        $report = $this->collect();

        $tile = $this->tile();
        $this->assertSame([CellApiTile::COUNT_EXCESS, 58, 60, 2, 3.45], [$tile->status, $tile->expected_count, $tile->unique_cells, $tile->excess_cells, $tile->excess_percent]);
        $this->assertStringNotContainsString('Significant', $tile->last_error);
        $this->assertSame(60, CellLocation::query()->count());           // nothing discarded
        $this->assertSame(0, CellApiTile::query()->whereNotNull('parent_id')->count()); // not split
        $this->assertSame([1, 2], [$report->tilesCountExcess, $report->countExcessCells]);
    }

    public function test_a_count_far_below_the_records_is_never_reported_as_verified(): void
    {
        // The count says 50 (exactly one page); 60 exist. Paging continues past the count until a short page.
        $this->dataset = $this->cells(60);
        $this->countOverride = 50;

        $this->collect();

        $tile = $this->tile();
        $this->assertSame([CellApiTile::COUNT_EXCESS, 50, 60, 10, 20.0], [$tile->status, $tile->expected_count, $tile->unique_cells, $tile->excess_cells, $tile->excess_percent]);
        $this->assertStringContainsString('Significant', $tile->last_error);
        $this->assertSame(60, CellLocation::query()->count());
    }

    public function test_full_pages_far_beyond_the_count_split_the_tile_or_flag_it_at_the_smallest_size(): void
    {
        $this->dataset = $this->cells(400);
        $this->countOverride = 40;
        config(['opencellid.area_fetch.min_tile_km' => 5]); // cannot split

        $this->collect();

        // Count 40 + 250 = cap at offset 290: pages 0, 50 … 250 are all full.
        $tile = $this->tile();
        $this->assertSame([CellApiTile::COUNT_EXCESS, 40, 300], [$tile->status, $tile->expected_count, $tile->unique_cells]);
        $this->assertStringContainsString('still receiving full pages', $tile->last_error);
        $this->assertSame(7, CellApiRequest::query()->count());
        $this->assertSame(300, CellLocation::query()->count());

        // With room to split, the same tile is split instead.
        config(['opencellid.area_fetch.min_tile_km' => 0.25]);
        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2, '--force' => true])->assertExitCode(0);
        $this->assertSame(CellApiTile::SPLIT, $this->tile()->status);
    }

    public function test_a_significant_shortfall_keeps_the_existing_handling(): void
    {
        $this->dataset = $this->cells(60);
        $this->countOverride = 90;

        $this->collect();

        $this->assertSame(CellApiTile::SPLIT, $this->tile()->status);
        $this->assertSame(4, CellApiTile::query()->whereNotNull('parent_id')->count());
    }

    // --- resume ------------------------------------------------------------------------------------------------------

    public function test_resume_fetches_only_pending_in_progress_and_retryable_failed_tiles(): void
    {
        $this->collect(); // creates the grid's root tile (empty dataset: unverified)
        $root = $this->tile();
        $make = fn (string $key, string $status, int $failures = 0) => CellApiTile::query()->create([
            'region_code' => 'test-one', 'grid_hash' => $root->grid_hash, 'tile_key' => $key, 'depth' => 0,
            'min_lat' => 28.60, 'min_lng' => 77.20, 'max_lat' => 28.605, 'max_lng' => 77.205, 'area_m2' => 300_000,
            'status' => $status, 'failures' => $failures, 'expected_count' => in_array($status, ['completed_verified', 'completed_with_tolerance_gap', 'completed_with_count_excess', 'partial_with_known_gap', 'partial'], true) ? 10 : null,
        ])->id;
        $ids = [];
        foreach (TileStatus::cases() as $status) {
            $ids[$status->value] = $make("x-{$status->value}", $status->value);
        }
        $ids['failed_exhausted'] = $make('x-failed-exhausted', 'failed', 3);
        $before = CellApiRequest::query()->count();

        $this->collect(resume: true);

        $requested = CellApiRequest::query()->where('id', '>', $before)->distinct()->pluck('tile_id')->sort()->values()->all();
        $this->assertSame(collect([$ids['pending'], $ids['in_progress'], $ids['failed']])->sort()->values()->all(), $requested);
        // Every terminal state was left exactly as it was.
        foreach (TileStatus::terminalValues() as $status) {
            $this->assertSame($status, CellApiTile::query()->find($ids[$status])->status, $status);
        }
        $this->assertSame('failed', CellApiTile::query()->find($ids['failed_exhausted'])->status);
    }

    public function test_rerunning_a_finished_grid_neither_duplicates_nor_deletes_cells(): void
    {
        $this->dataset = $this->cells(60);
        $this->collect();
        $this->collect();
        $this->assertSame(60, CellLocation::query()->count());
        $this->assertSame(3, CellApiRequest::query()->count()); // nothing fetched again

        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2, '--force' => true])->assertExitCode(0);
        $this->assertSame(60, CellLocation::query()->count());
        $this->assertSame(60, (int) DB::table('cell_locations')->selectRaw('COUNT(DISTINCT cell_id) as n')->value('n'));
    }

    // --- migration ---------------------------------------------------------------------------------------------------

    public function test_the_legacy_completed_status_is_split_with_an_audit_row_per_tile(): void
    {
        $make = fn (string $key, string $status, ?int $expected, int $unique, ?int $parent = null) => CellApiTile::query()->create([
            'region_code' => 'delhi-ncr', 'grid_hash' => 'testgrid00000000', 'tile_key' => $key, 'parent_id' => $parent, 'depth' => $parent ? 1 : 0,
            'min_lat' => 28.6, 'min_lng' => 77.2, 'max_lat' => 28.61, 'max_lng' => 77.21, 'area_m2' => 1_000_000, 'status' => $status,
            'expected_count' => $expected, 'unique_cells' => $unique, 'fetched_rows' => $unique, 'next_offset' => $unique,
            'last_fetched_at' => '2026-11-06 13:37:00', 'completed_at' => '2026-11-06 13:37:00',
        ]);
        foreach (range(1, 4) as $i) {
            $make("u{$i}", 'completed', null, 10 * $i);          // never counted
        }
        $make('v1', 'completed', 60, 60);                          // exact
        $make('v2', 'completed', 114, 114);
        $short = $make('t1', 'completed', 114, 113);              // one short
        $excess = $make('e1', 'completed', 58, 60);               // more than counted
        $gap = $make('g1', 'partial_with_known_gap', 196, 190);   // untouched
        $split = $make('s1', 'split', 278, 50);                   // untouched, with a pending child
        $child = $make('s1/0', 'pending', null, 0, $split->id);
        CellLocation::query()->create(['source' => 'opencellid', 'acquisition_method' => 'area_api', 'radio_type' => 'LTE', 'mcc' => 404, 'mnc' => 99,
            'area_code' => 9001, 'cell_id' => 900001, 'latitude' => 28.6, 'longitude' => 77.2, 'quality' => 'low', 'region_code' => 'delhi-ncr', 'imported_at' => now()]);

        $counts = app(TileStatusReclassifier::class)->reclassify();

        $this->assertSame(['completed_unverified' => 4, 'completed_verified' => 2, 'completed_with_count_excess' => 1, 'completed_with_tolerance_gap' => 1], $counts);
        $short->refresh();
        $this->assertSame([CellApiTile::TOLERANCE_GAP, 114, 113, 1, 0.88], [$short->status, $short->expected_count, $short->unique_cells, $short->gap_cells, $short->gap_percent]);
        $this->assertSame('2026-11-06 13:37:00', $short->gap_recorded_at->toDateTimeString());
        $this->assertSame([CellApiTile::COUNT_EXCESS, 2, 3.45], [$excess->refresh()->status, $excess->excess_cells, $excess->excess_percent]);
        $this->assertSame([CellApiTile::KNOWN_GAP, CellApiTile::SPLIT, CellApiTile::PENDING], [$gap->refresh()->status, $split->refresh()->status, $child->refresh()->status]);
        $this->assertSame($split->id, $child->parent_id);
        $this->assertSame(0, CellApiTile::query()->where('status', 'completed')->count());
        $this->assertSame(8, CellDataCorrection::query()->where('field', 'status')->where('old_value', 'completed')->count());
        $audit = CellDataCorrection::query()->where('subject_id', $short->id)->sole();
        $this->assertSame(['completed', 'completed_with_tolerance_gap'], [$audit->old_value, $audit->new_value]);
        $this->assertStringContainsString('1 short', $audit->reason);

        // Rerun: nothing left to change, no new audit rows, nothing deleted.
        $this->assertSame([], app(TileStatusReclassifier::class)->reclassify());
        $this->assertSame(8, CellDataCorrection::query()->count());
        $this->assertSame([11, 1], [CellApiTile::query()->count(), CellLocation::query()->count()]);
    }

    public function test_both_new_migrations_can_be_run_again_safely(): void
    {
        $known = require database_path('migrations/2026_11_06_160000_add_cell_known_gaps_and_corrections.php');
        $states = require database_path('migrations/2026_11_08_100000_split_completed_cell_tile_states.php');

        // Already applied by RefreshDatabase: running up() again must neither fail nor change anything.
        $known->up();
        $states->up();
        $states->up();

        $this->assertSame(0, CellDataCorrection::query()->count());
    }

    // --- reports -----------------------------------------------------------------------------------------------------

    public function test_every_report_distinguishes_verified_from_other_completed_states(): void
    {
        $this->dataset = $this->cells(60);
        $this->countOverride = 58;
        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2])
            ->expectsOutputToContain('completed with count excess')
            ->expectsOutputToContain('completed, more records than counted')
            ->assertExitCode(0);

        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        $data = $this->getJson('/api/v1/admin/cell-imports/api-usage')->assertOk()->json('data');
        $this->assertSame(['completed_verified' => 0, 'completed_unverified' => 0, 'completed_with_tolerance_gap' => 0, 'completed_with_count_excess' => 1,
            'partial_with_known_gap' => 0, 'partial' => 0, 'split' => 0, 'pending' => 0, 'failed' => 0, 'legacy_completed' => 0], $data['tiles']);
        $this->assertSame(['tiles' => 1, 'extra_cells' => 2, 'significant_tiles' => 0], $data['discrepancies']['count_excess']);
        $this->assertStringContainsString('Only completed_verified', $data['discrepancies']['note']);

        $this->artisan('railverse:opencellid:status', ['--region' => 'test-one'])
            ->expectsOutputToContain('tiles: completed, count verified (exact)')
            ->expectsOutputToContain('tiles: completed, NOT verified')
            ->expectsOutputToContain('tiles: completed with count excess')
            ->assertExitCode(0);
    }

    public function test_status_labels_never_call_a_non_exact_state_verified(): void
    {
        foreach (TileStatus::cases() as $status) {
            $this->assertSame($status === TileStatus::CompletedVerified, $status->isIndependentlyVerified(), $status->value);
            if ($status !== TileStatus::CompletedVerified) {
                $this->assertStringNotContainsString('verified (exact)', $status->label());
            }
        }
        $this->assertSame(['pending', 'in_progress', 'failed'], array_values(array_map(fn ($s) => $s->value,
            array_filter(TileStatus::cases(), fn ($s) => ! $s->isTerminal()))));
    }
}
