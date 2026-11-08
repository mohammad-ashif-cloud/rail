<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Api\AreaCollector;
use App\Domain\CellNetwork\Api\CreditLedger;
use App\Domain\CellNetwork\Api\KnownGapReclassifier;
use App\Domain\CellNetwork\Api\OpenCellIdClient;
use App\Domain\CellNetwork\Api\RunCreditCorrector;
use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The four fixes from the 2026-11-06 collection audit: invocation vs run reporting, the run-credit correction,
 * monotonic dashboard reconciliation and known-gap tiles. A fake area API only; no real requests.
 */
class CellAuditFixesTest extends TestCase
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
        $this->travelTo(CarbonImmutable::parse('2026-11-06 14:00:00', 'UTC'));
        config([
            'opencellid.enabled' => true,
            'opencellid.api.key' => 'test-key-not-real-0004',
            'opencellid.api.daily_credit_limit' => 5000,
            'opencellid.api.credit_reserve' => 500,
            'opencellid.regions.test-one' => ['name' => 'Test One', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.21]],
            'opencellid.regions.test-two' => ['name' => 'Test Two', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.23]],
        ]);
        Http::fake(fn (Request $r) => $this->serve($r));
    }

    private function cell(int $i, float $lon = 77.2017): array
    {
        return ['lat' => 28.6013 + ($i % 7) * 0.0011, 'lon' => $lon + ($i % 5) * 0.0013, 'mcc' => 404, 'mnc' => 99, 'lac' => 9001,
            'cellid' => 900000 + $i, 'averageSignalStrength' => 0, 'range' => 1000, 'samples' => 1, 'changeable' => 1, 'radio' => 'LTE'];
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

    private function fetch(array $options = [])
    {
        return $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2, ...$options]);
    }

    private function collect(string $region = 'test-one', bool $resume = false, bool $refreshGaps = false)
    {
        return app(AreaCollector::class)->run(app(RegionRegistry::class)->get($region), [], 2.0, null, null, $resume, false, false, null, $refreshGaps);
    }

    private function logged(string $endpoint, int $estimated, int $count = 1, ?int $importId = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            CellApiRequest::query()->create(['import_id' => $importId, 'endpoint' => $endpoint, 'params' => [], 'outcome' => 'ok',
                'status' => CellApiRequest::SETTLED, 'result_count' => $estimated, 'estimated_credits' => $estimated, 'requested_at' => now()]);
        }
    }

    // --- Fix 1: invocation vs run totals ------------------------------------------------------------------------------

    public function test_a_resumed_run_reports_this_invocation_and_the_run_total_separately(): void
    {
        config(['opencellid.api.daily_credit_limit' => 52, 'opencellid.api.credit_reserve' => 0]);
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 120));

        $first = $this->collect();
        $this->assertSame(['requests' => 2, 'credits' => 52, 'cells_returned' => 50],
            array_intersect_key($first->invocation(), array_flip(['requests', 'credits', 'cells_returned'])));
        $this->assertSame($first->invocation(), $first->runTotals());

        $this->travel(25)->hours();
        $second = $this->collect(resume: true);

        // This invocation: only the page at offset 50. The run: both invocations.
        $this->assertSame([1, 50, 50, 50], [$second->invocation()['requests'], $second->invocation()['credits'], $second->invocation()['cells_returned'], $second->invocation()['inserted']]);
        $this->assertSame([3, 102, 100, 100], [$second->runTotals()['requests'], $second->runTotals()['credits'], $second->runTotals()['cells_returned'], $second->runTotals()['inserted']]);
        $run = CellDatasetImport::query()->sole();
        $this->assertSame([3, 102, 100, 100], [$run->api_requests, $run->api_credits, $run->total_rows, $run->inserted_rows]);
        // The run's credits always equal its request log.
        $this->assertSame($run->api_credits, (int) CellApiRequest::query()->where('import_id', $run->id)->sum('estimated_credits'));
        $this->assertSame(['in_progress' => 1], $second->tilesByStatus);

        $this->travel(25)->hours();
        $this->fetch(['--resume' => true])
            ->expectsOutputToContain('Run #1 total')
            ->expectsOutputToContain('Tiles this invocation')
            ->expectsOutputToContain('Tiles of this grid (all runs)')
            ->assertExitCode(0);
        $this->assertSame(122, CellDatasetImport::query()->sole()->api_credits);
    }

    // --- Fix 2: historical run credits ----------------------------------------------------------------------------------

    public function test_run_credits_are_re_derived_from_the_request_log_idempotently(): void
    {
        $this->makeCellRows(3);
        $api = CellDatasetImport::query()->create(['source' => 'opencellid', 'region_code' => 'delhi-ncr', 'mode' => 'api', 'acquisition_method' => 'area_api',
            'original_filename' => 'api:cell/getInArea', 'file_checksum' => str_repeat('a', 64), 'status' => 'paused', 'api_credits' => 4194]);
        $ok = CellDatasetImport::query()->create(['source' => 'opencellid', 'region_code' => 'delhi-ncr', 'mode' => 'api', 'acquisition_method' => 'area_api',
            'original_filename' => 'api:cell/getInArea', 'file_checksum' => str_repeat('b', 64), 'status' => 'completed', 'api_credits' => 7]);
        $csv = CellDatasetImport::query()->create(['source' => 'opencellid', 'region_code' => 'delhi-ncr', 'mode' => 'full',
            'original_filename' => 'test.csv', 'file_checksum' => str_repeat('c', 64), 'status' => 'completed', 'api_credits' => 0]);
        // The audited run: 224 + 6 (first invocation, re-estimated) + 4,127 cells + 26 counts × 2 = 4,409.
        $this->logged(OpenCellIdClient::AREA, 224, 1, $api->id);
        $this->logged(OpenCellIdClient::AREA_SIZE, 2, 3, $api->id);
        $this->logged(OpenCellIdClient::AREA, 4127, 1, $api->id);
        $this->logged(OpenCellIdClient::AREA_SIZE, 2, 26, $api->id);
        $this->logged(OpenCellIdClient::AREA, 7, 1, $ok->id);

        $changes = app(RunCreditCorrector::class)->correct();

        $this->assertSame([['import_id' => $api->id, 'old' => 4194, 'new' => 4409]], $changes);
        $this->assertSame([4409, 7, 0], [$api->refresh()->api_credits, $ok->refresh()->api_credits, $csv->refresh()->api_credits]);
        $audit = CellDataCorrection::query()->sole();
        $this->assertSame(['cell_dataset_imports', $api->id, 'api_credits', '4194', '4409'], [$audit->subject_table, $audit->subject_id, $audit->field, $audit->old_value, $audit->new_value]);
        $this->assertStringContainsString('cell_api_requests.estimated_credits', $audit->reason);

        // Idempotent: nothing more to do, no new audit rows; cell records untouched.
        $this->assertSame([], app(RunCreditCorrector::class)->correct());
        $this->assertSame(1, CellDataCorrection::query()->count());
        $this->assertSame(3, CellLocation::query()->count());
    }

    // --- Fix 3: monotonic dashboard reconciliation ----------------------------------------------------------------------

    public function test_a_delayed_dashboard_snapshot_never_reduces_known_usage(): void
    {
        $ledger = app(CreditLedger::class);
        // Morning: the first run (230) is logged; the dashboard also saw 66 credits of probes made outside RailVerse.
        $this->logged(OpenCellIdClient::AREA, 230);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288', 'getInAreaSize=4:8']])->assertExitCode(0);
        $this->assertSame(296, $ledger->usedEstimate());

        // Afternoon: 4,179 more logged; the dashboard screenshot was taken before the last 243 credits appeared.
        $this->logged(OpenCellIdClient::AREA, 4179);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=235:4174', 'getInAreaSize=29:58']])
            ->expectsOutputToContain('not above the local estimate')
            ->expectsOutputToContain('Counted against the budget for 2026-11-06: 66 credits')
            ->assertExitCode(0);

        // 4,409 logged + the 66 probe credits; the lower snapshot did not erase them.
        $this->assertSame(4475, $ledger->usedEstimate());
        $this->assertSame(25, $ledger->remainingEstimate());
        $this->assertSame(2, CellApiUsageReconciliation::query()->active()->count());
    }

    public function test_repeated_and_larger_entries_count_once_and_only_upwards(): void
    {
        $ledger = app(CreditLedger::class);
        $this->logged(OpenCellIdClient::AREA, 230);
        foreach (range(1, 3) as $i) {
            $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288', 'getInAreaSize=4:8']])->assertExitCode(0);
        }
        $this->assertSame(296, $ledger->usedEstimate());

        // A later, higher dashboard figure raises the excess.
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=13:300']])->assertExitCode(0);
        $this->assertSame(300, $ledger->usedEstimate());
        // Other days add their own excess.
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-05', '--endpoint' => ['getInArea=1:10']])->assertExitCode(0);
        $this->assertSame(310, $ledger->usedEstimate());
    }

    public function test_a_wrong_entry_is_replaced_only_by_an_explicit_correction(): void
    {
        $ledger = app(CreditLedger::class);
        $this->logged(OpenCellIdClient::AREA, 230);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:2880']])->assertExitCode(0);
        $typo = CellApiUsageReconciliation::query()->sole();
        $this->assertSame(2880, $ledger->usedEstimate());

        // A correction needs a reason and the same day.
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288'], '--corrects' => $typo->id])
            ->expectsOutputToContain('needs a reason')->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-05', '--endpoint' => ['getInArea=12:288'], '--corrects' => $typo->id, '--reason' => 'Typo: extra zero'])
            ->expectsOutputToContain('is for 2026-11-06')->assertExitCode(2);

        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288'], '--corrects' => $typo->id, '--reason' => 'Typo: extra zero'])
            ->expectsOutputToContain("Entry #{$typo->id} is superseded")->assertExitCode(0);

        $fix = CellApiUsageReconciliation::query()->latest('id')->first();
        $this->assertSame([$fix->id, $typo->id, 'Typo: extra zero'], [$typo->refresh()->superseded_by, $fix->corrects_id, $fix->correction_reason]);
        $this->assertSame(288, $ledger->usedEstimate());
        // History kept; a superseded entry cannot be corrected twice.
        $this->assertSame(2, CellApiUsageReconciliation::query()->count());
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288'], '--corrects' => $typo->id, '--reason' => 'Again'])
            ->expectsOutputToContain('already corrected')->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['--list' => true])->expectsOutputToContain("superseded by #{$fix->id}")->assertExitCode(0);
    }

    public function test_admins_can_correct_an_entry_through_the_api(): void
    {
        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        $body = ['usage_date' => '2026-11-06', 'endpoints' => [['endpoint' => 'getInArea', 'requests' => 12, 'credits' => 2880]]];
        $id = $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', $body)->assertCreated()->json('data.id');

        $fixed = [...$body, 'endpoints' => [['endpoint' => 'getInArea', 'requests' => 12, 'credits' => 288]], 'corrects_id' => $id];
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', $fixed)->assertStatus(422)->assertJsonValidationErrors('correction_reason', 'error.details');
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', [...$fixed, 'usage_date' => '2026-11-05', 'correction_reason' => 'Typo in credits'])
            ->assertStatus(422)->assertJsonValidationErrors('corrects_id', 'error.details');
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', [...$fixed, 'correction_reason' => 'Typo in credits'])
            ->assertCreated()->assertJsonPath('data.corrects_id', $id)->assertJsonPath('data.correction_reason', 'Typo in credits');

        $this->getJson('/api/v1/admin/cell-imports/api-usage/reconciliations')->assertOk()
            ->assertJsonPath('data.1.superseded_by', CellApiUsageReconciliation::query()->latest('id')->value('id'));
    }

    // --- Fix 4: known gaps ------------------------------------------------------------------------------------------------

    public function test_a_small_count_gap_after_full_paging_is_recorded_not_split(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 80));
        $this->countOverride = 84; // 4 short = 4.76 %: above the 2 % tolerance, below 10 %

        $report = $this->collect();

        $tile = CellApiTile::query()->sole();
        $this->assertSame([CellApiTile::KNOWN_GAP, 84, 80, 4, 4.76], [$tile->status, $tile->expected_count, $tile->unique_cells, $tile->gap_cells, $tile->gap_percent]);
        $this->assertNotNull($tile->gap_recorded_at);
        $this->assertNull($tile->completed_at);   // never presented as complete
        $this->assertStringContainsString('Not verified complete', $tile->last_error);
        $this->assertSame(0, CellApiTile::query()->whereNotNull('parent_id')->count());
        // Page 0, count, page 50 (short, so the end): no extra page, no refetch of the same cells.
        $this->assertSame(3, CellApiRequest::query()->count());
        $this->assertSame([1, 4, 0], [$report->tilesKnownGap, $report->knownGapCells, $report->tilesVerified]);
        $this->assertSame(80, CellLocation::query()->count());
    }

    public function test_a_known_gap_tile_is_only_fetched_again_on_request(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 80));
        $this->countOverride = 84;
        $this->collect();

        // A later run leaves it alone.
        $this->collect();
        $this->assertSame(3, CellApiRequest::query()->count());

        // A targeted refresh fetches it again; now the count matches and it is complete.
        $this->countOverride = null;
        $report = $this->collect(refreshGaps: true);
        $this->assertSame(1, $report->tilesRefreshQueued);
        $this->assertSame(6, CellApiRequest::query()->count());
        $this->assertSame(CellApiTile::VERIFIED, CellApiTile::query()->sole()->status);
        $this->assertSame(80, CellLocation::query()->count());
    }

    public function test_a_large_count_gap_still_splits_the_tile(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 100));
        $this->countOverride = 150; // 33 % short

        $this->collect();

        $root = CellApiTile::query()->whereNull('parent_id')->sole();
        $this->assertSame(CellApiTile::SPLIT, $root->status);
        $this->assertStringContainsString('Counted 150 but received 100', $root->last_error);
        $this->assertNull($root->gap_cells);
    }

    public function test_tiles_above_250_cells_are_still_split_before_paging(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 300));

        $this->collect();

        $root = CellApiTile::query()->whereNull('parent_id')->sole();
        $this->assertSame([CellApiTile::SPLIT, 300, 50], [$root->status, $root->expected_count, $root->fetched_rows]);
        $this->assertSame(2, CellApiRequest::query()->where('tile_id', $root->id)->count()); // first page + count only
        $this->assertSame(300, CellLocation::query()->count());
    }

    public function test_known_gaps_are_visible_in_every_report(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 80));
        $this->countOverride = 84;

        $this->fetch()->expectsOutputToContain('partial with known gap')->expectsOutputToContain('fetch them again with --refresh-gaps')->assertExitCode(0);

        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        $data = $this->getJson('/api/v1/admin/cell-imports/api-usage')->json('data');
        $this->assertSame(1, $data['tiles']['partial_with_known_gap']);
        $this->assertSame(0, $data['tiles']['completed_verified']);
        $this->assertSame(0, $data['tiles']['completed_with_tolerance_gap']);
        $this->assertSame([1, 4], [$data['known_gaps']['tiles'], $data['known_gaps']['missing_cells']]);
        $this->artisan('railverse:opencellid:status', ['--region' => 'test-one'])->expectsOutputToContain('tiles: partial with known gap (not complete)')->assertExitCode(0);
    }

    public function test_resume_continues_after_a_known_gap_tile_without_refetching_it(): void
    {
        // Two tiles: the western one has a small gap; the budget runs out before the eastern one.
        $this->dataset = [...array_map(fn ($i) => $this->cell($i), range(1, 60)), ...array_map(fn ($i) => $this->cell(1000 + $i, 77.2217), range(1, 10))];
        $this->countOverride = 63;
        config(['opencellid.api.daily_credit_limit' => 111, 'opencellid.api.credit_reserve' => 0]);

        $first = $this->collect('test-two');
        $this->assertSame([CellDatasetImport::PAUSED, 1], [$first->status, $first->tilesKnownGap]);
        // The eastern tile was picked, then the budget stopped the run before its first request: nothing fetched yet.
        $this->assertSame([CellApiTile::KNOWN_GAP, CellApiTile::IN_PROGRESS], CellApiTile::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(0, CellApiTile::query()->orderByDesc('id')->value('fetched_rows'));

        $this->travel(25)->hours();
        $this->countOverride = null;
        $second = $this->collect('test-two', resume: true);

        $this->assertSame(CellDatasetImport::COMPLETED, $second->status);
        $this->assertSame([CellApiTile::KNOWN_GAP, CellApiTile::UNVERIFIED], CellApiTile::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, $second->invocation()['requests']); // only the eastern tile
        $this->assertSame(70, CellLocation::query()->count());
    }

    public function test_existing_split_tiles_with_a_small_gap_are_reclassified_once_with_an_audit_trail(): void
    {
        $tile = fn (string $key, string $status, ?int $expected, int $unique, ?string $error, ?int $parent = null) => CellApiTile::query()->create([
            'region_code' => 'delhi-ncr', 'grid_hash' => 'testgrid00000000', 'tile_key' => $key, 'parent_id' => $parent, 'depth' => $parent ? 1 : 0,
            'min_lat' => 28.6, 'min_lng' => 77.2, 'max_lat' => 28.61, 'max_lng' => 77.21, 'area_m2' => 1_000_000, 'status' => $status,
            'expected_count' => $expected, 'unique_cells' => $unique, 'fetched_rows' => $unique, 'next_offset' => $unique, 'last_error' => $error,
            'last_fetched_at' => '2026-11-06 13:36:29',
        ]);
        $small = $tile('r9c51', 'split', 196, 190, 'Counted 196 but received 190 unique cells: split.');
        foreach (range(0, 3) as $q) {
            $tile("r9c51/{$q}", 'pending', null, 0, null, $small->id);
        }
        $preSplit = $tile('r8c51', 'split', 278, 50, '278 cells: split instead of paging.');
        $tile('r8c51/0', 'pending', null, 0, null, $preSplit->id);
        $large = $tile('r1c1', 'split', 100, 80, 'Counted 100 but received 80 unique cells: split.');
        $started = $tile('r2c2', 'split', 91, 87, 'Counted 91 but received 87 unique cells: split.');
        $tile('r2c2/0', 'completed', null, 20, null, $started->id);

        $this->assertSame([$small->id], app(KnownGapReclassifier::class)->reclassify());

        $small->refresh();
        $this->assertSame([CellApiTile::KNOWN_GAP, 6, 3.06, '2026-11-06 13:36:29'], [$small->status, $small->gap_cells, $small->gap_percent, $small->gap_recorded_at->toDateTimeString()]);
        $this->assertSame(0, CellApiTile::query()->where('parent_id', $small->id)->count());
        $this->assertSame(['split', 'split', 'split'], [$preSplit->refresh()->status, $large->refresh()->status, $started->refresh()->status]);
        $audit = CellDataCorrection::query()->sole();
        $this->assertSame(['cell_api_tiles', $small->id, 'split', 'partial_with_known_gap'], [$audit->subject_table, $audit->subject_id, $audit->old_value, $audit->new_value]);
        $this->assertStringContainsString('Removed 4 never-fetched quadrant tiles', $audit->reason);

        $this->assertSame([], app(KnownGapReclassifier::class)->reclassify());
        $this->assertSame(1, CellDataCorrection::query()->count());
    }

    private function makeCellRows(int $n): void
    {
        foreach (range(1, $n) as $i) {
            CellLocation::query()->create(['source' => 'opencellid', 'acquisition_method' => 'area_api', 'radio_type' => 'LTE', 'mcc' => 404, 'mnc' => 99,
                'area_code' => 9001, 'cell_id' => 950000 + $i, 'latitude' => 28.6, 'longitude' => 77.2, 'quality' => 'low', 'region_code' => 'delhi-ncr',
                'coordinate_precision' => 'coarse_api_estimate', 'coordinate_decimals' => 2, 'imported_at' => now()]);
        }
    }
}
