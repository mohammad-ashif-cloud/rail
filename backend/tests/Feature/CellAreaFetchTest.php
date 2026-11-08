<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Api\OpenCellIdClient;
use App\Domain\CellNetwork\Api\RailCorridor;
use App\Domain\CellNetwork\Api\TileGrid;
use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\Region;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCellFixtures;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

/**
 * API area collection against a fake OpenCelliD server (automated tests only; nothing here reaches a real database
 * or the real API). The fake filters its dataset by BBOX, pages by offset and rounds coordinates to 2 decimals for
 * MCC 404-406, as the docs describe.
 */
class CellAreaFetchTest extends TestCase
{
    use BuildsCellFixtures, BuildsRailwayFixtures, RefreshDatabase;

    private const KEY = 'test-key-not-real-0002';

    /** @var list<array<string, mixed>> cells with precise coordinates */
    private array $dataset = [];

    /** @var list<array{0: int, 1: array|string}> forced responses for the next requests */
    private array $queue = [];

    /** Overrides getInAreaSize's answer (to simulate a count that changes while paging). */
    private ?int $countOverride = null;

    /** offset => cells forced into that page (to simulate reordering/duplicates). */
    private array $pageOverride = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'UTC'));
        config([
            'opencellid.enabled' => true,
            'opencellid.api.key' => self::KEY,
            'opencellid.api.daily_credit_limit' => 5000,
            'opencellid.api.credit_reserve' => 500,
            'opencellid.api.backoff_seconds' => [2, 10],
            // Two test regions inside Delhi: one tile (about 1.1 × 1 km) and two tiles side by side.
            'opencellid.regions.test-one' => ['name' => 'Test One', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.21]],
            'opencellid.regions.test-two' => ['name' => 'Test Two', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.23]],
        ]);
        Http::fake(fn (Request $request) => $this->serve($request));
    }

    protected function tearDown(): void
    {
        $this->cleanUpExportFiles();
        parent::tearDown();
    }

    private function cell(int $i, array $overrides = []): array
    {
        return [
            'lat' => 28.6013 + ($i % 7) * 0.0011, 'lon' => 77.2017 + ($i % 5) * 0.0013, 'mcc' => 404, 'mnc' => 99, 'lac' => 9001,
            'cellid' => 900000 + $i, 'averageSignalStrength' => 0, 'range' => 1000, 'samples' => 1, 'changeable' => 1, 'radio' => 'LTE',
            'rnc' => 0, 'cid' => 0, 'tac' => 9001, 'sid' => 0, 'nid' => 0, 'bid' => 0, ...$overrides,
        ];
    }

    private function serve(Request $request)
    {
        if ($this->queue !== []) {
            [$status, $body] = array_shift($this->queue);

            return Http::response($body, $status);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        [$minLat, $minLng, $maxLat, $maxLng] = array_map('floatval', explode(',', $q['BBOX']));
        $matching = array_values(array_filter($this->dataset, fn ($c) => $c['lat'] >= $minLat && $c['lat'] <= $maxLat && $c['lon'] >= $minLng && $c['lon'] <= $maxLng
            && (! isset($q['radio']) || $c['radio'] === $q['radio']) && (! isset($q['mcc']) || $c['mcc'] == $q['mcc']) && (! isset($q['mnc']) || $c['mnc'] == $q['mnc'])));
        $round = fn ($c) => [...$c, 'lat' => round($c['lat'], $c['mcc'] >= 404 && $c['mcc'] <= 406 ? 2 : 3), 'lon' => round($c['lon'], $c['mcc'] >= 404 && $c['mcc'] <= 406 ? 2 : 3)];

        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), 'getInAreaSize')) {
            return Http::response(['count' => $this->countOverride ?? count($matching)]);
        }
        $offset = (int) ($q['offset'] ?? 0);
        $page = $this->pageOverride[$offset] ?? array_slice($matching, $offset, (int) $q['limit']);

        return Http::response(['count' => count($page), 'cells' => array_map($round, $page)]);
    }

    private function fetch(array $options = [])
    {
        return $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2, ...$options]);
    }

    private function sentTo(string $endpoint): array
    {
        return CellApiRequest::query()->where('endpoint', $endpoint)->orderBy('id')->get()->all();
    }

    // --- tiles -------------------------------------------------------------------------------------------------

    public function test_delhi_tiles_all_stay_under_the_area_limit_and_cover_the_region(): void
    {
        $region = app(RegionRegistry::class)->get('delhi-ncr');
        $grid = app(TileGrid::class);

        $tiles = $grid->plan($region, 1.8);

        $this->assertGreaterThan(4000, count($tiles));
        $this->assertCount(count($tiles), array_unique(array_column($tiles, 'key')));
        foreach ($tiles as $t) {
            $this->assertLessThanOrEqual(4_000_000 * 0.9, $t['area_m2']);
            $this->assertGreaterThanOrEqual(28.0, $t['min_lat']);
            $this->assertLessThanOrEqual(77.8, $t['max_lng']);
        }
        // Rows are sized from their own latitude: the southern row has more, narrower columns... or equal, never wider.
        $south = array_filter($tiles, fn ($t) => $t['min_lat'] == 28.0);
        $north = array_filter($tiles, fn ($t) => $t['max_lat'] == 29.2);
        $this->assertGreaterThanOrEqual(count($north), count($south));
        $regionArea = OpenCellIdClient::boxAreaM2($region->bbox);
        $this->assertEqualsWithDelta($regionArea, array_sum(array_column($tiles, 'area_m2')), $regionArea * 0.001);
    }

    public function test_tile_size_cannot_exceed_the_api_limit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(TileGrid::class)->plan(app(RegionRegistry::class)->get('delhi-ncr'), 2.5);
    }

    public function test_even_the_largest_allowed_tile_size_is_capped_by_area(): void
    {
        foreach (app(TileGrid::class)->plan(app(RegionRegistry::class)->get('delhi-ncr'), 2.0) as $t) {
            $this->assertLessThanOrEqual(3_600_000, $t['area_m2']);
        }
    }

    public function test_railway_corridor_and_polygon_filters_keep_only_relevant_tiles(): void
    {
        $this->makeTrain('90021', [['TDLA', 28.60, 77.10, null, '10:00:00'], ['TDLB', 28.80, 77.10, '10:30:00', null]]);
        $region = app(RegionRegistry::class)->get('delhi-ncr');
        $grid = app(TileGrid::class);

        $corridor = RailCorridor::forRegion($region, 2);
        $tiles = $grid->plan($region, 1.8, $corridor);

        $this->assertSame(1, $corridor->segmentCount());
        $this->assertGreaterThan(5, count($tiles));
        $this->assertLessThan(100, count($tiles));
        foreach ($tiles as $t) {
            $this->assertTrue($t['min_lng'] < 77.16 && $t['max_lng'] > 77.04 && $t['max_lat'] > 28.55 && $t['min_lat'] < 28.85);
        }

        $west = new Region('test-west', 'Test West', $region->bbox, [[76.4, 28.0], [76.6, 28.0], [76.4, 28.2], [76.4, 28.0]]);
        $this->assertLessThan(200, count($grid->plan($west, 1.8)));
    }

    // --- requests ----------------------------------------------------------------------------------------------

    public function test_requests_follow_the_documented_contract_and_store_coarse_records(): void
    {
        $this->dataset = [$this->cell(1), $this->cell(2, ['radio' => 'NR', 'lac' => 70000]), $this->cell(3, ['mcc' => 310, 'mnc' => 410])];

        $this->fetch()->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            ksort($q);

            return str_starts_with($r->url(), 'https://opencellid.org/cell/getInArea?')
                && $q === ['BBOX' => '28.6,77.2,28.61,77.21', 'format' => 'json', 'key' => self::KEY, 'limit' => '50', 'offset' => '0'];
        });
        $lte = CellLocation::query()->where('cell_id', 900001)->sole();
        $this->assertSame('area_api', $lte->acquisition_method->value);
        $this->assertSame('coarse_api_estimate', $lte->coordinate_precision);
        $this->assertSame(2, $lte->coordinate_decimals);
        $this->assertSame(28.6, $lte->latitude);               // as returned, not adjusted
        $this->assertSame(77.2, $lte->longitude);
        $this->assertSame(9001, $lte->area_code);              // lac → area code (TAC for LTE)
        $this->assertNull($lte->unit);                         // not returned by the API
        $this->assertNull($lte->source_updated_at);            // not returned: never invented
        $this->assertNull($lte->average_signal);               // 0 is not a measurement
        $this->assertSame('2026-11-06T10:00:00Z', $lte->source_retrieved_at->toIso8601ZuluString());
        $this->assertSame(['rnc' => 0, 'cid' => 0, 'tac' => 9001, 'sid' => 0, 'nid' => 0, 'bid' => 0], $lte->source_metadata);
        $this->assertSame('low', $lte->quality->value);        // samples 1
        $nr = CellLocation::query()->where('cell_id', 900002)->sole();
        $this->assertSame(70000, $nr->area_code);              // 24-bit NR TAC allowed
        $us = CellLocation::query()->where('mcc', 310)->sole();
        $this->assertSame('api_rounded', $us->coordinate_precision);
        $this->assertSame(3, $us->coordinate_decimals);

        $run = CellDatasetImport::query()->sole();
        $this->assertSame(['api', 'area_api', 'completed', 1, 3, 3], [$run->mode, $run->acquisition_method, $run->status, $run->api_requests, $run->api_credits, $run->inserted_rows]);
        // Estimated: 1 credit per cell returned by getInArea (3 cells).
        $request = CellApiRequest::query()->sole();
        $this->assertArrayNotHasKey('key', $request->params);
        $this->assertSame(3, $request->result_count);
        $this->assertSame('completed_unverified', CellApiTile::query()->sole()->status);
    }

    public function test_filters_are_sent_as_documented_parameters(): void
    {
        $this->fetch(['--mcc' => 404, '--mnc' => 99, '--radio' => 'lte'])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'mcc=404') && str_contains($r->url(), 'mnc=99') && str_contains($r->url(), 'radio=LTE'));
        $this->fetch(['--radio' => 'WIFI'])->assertExitCode(2);
        $this->fetch(['--tile-size' => 3])->assertExitCode(1);
    }

    public function test_a_zero_result_tile_costs_one_credit(): void
    {
        $this->fetch()->assertExitCode(0);

        $this->assertCount(1, CellApiRequest::all());
        $this->assertSame('completed_unverified', CellApiTile::query()->sole()->status);
        $this->assertSame(0, CellLocation::query()->count());
    }

    public function test_authentication_failure_stops_the_run_without_retries(): void
    {
        $this->queue = [[401, ['error' => 'API Key not known', 'code' => 2]]];

        $this->fetch()->expectsOutputToContain('rejected the API key')->assertExitCode(1);

        Http::assertSentCount(1);
        $this->assertSame('failed', CellDatasetImport::query()->sole()->status);
        Sleep::assertNeverSlept();
    }

    public function test_application_errors_with_http_200_are_detected(): void
    {
        // Invalid input on the first tile (HTTP 200 + code 3): that tile fails, the run goes on.
        $this->queue = [[200, ['error' => 'Invalid input data', 'code' => 3]]];
        $this->dataset = [$this->cell(1, ['lon' => 77.225])];

        $this->fetch(['--region' => 'test-two'])->assertExitCode(0);

        $tiles = CellApiTile::query()->orderBy('id')->pluck('status')->all();
        $this->assertSame(['failed', 'completed_unverified'], $tiles);
        $this->assertSame(1, CellLocation::query()->count());
        $this->assertSame(3, CellApiRequest::query()->where('outcome', 'invalid_input')->value('app_error_code'));
    }

    public function test_transient_errors_are_retried_with_backoff_then_the_tile_fails(): void
    {
        // Code 1 from an area endpoint can mean a temporary outage; then a 500 and a connection-level 503.
        $this->queue = [[200, ['error' => 'Cell not found', 'code' => 1]], [500, 'oops'], [503, 'down']];

        $this->fetch()->assertExitCode(0);

        $this->assertSame(3, CellApiRequest::query()->count());
        $this->assertSame('failed', CellApiTile::query()->sole()->status);
        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(10)->seconds()]);
    }

    // --- pagination ----------------------------------------------------------------------------------------------

    public function test_a_full_first_page_is_counted_then_paged_by_offset(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 120));

        $this->fetch()->assertExitCode(0);

        $calls = array_map(fn ($r) => [$r->endpoint, $r->params['offset'] ?? null], CellApiRequest::query()->orderBy('id')->get()->all());
        $this->assertSame([['/cell/getInArea', 0], ['/cell/getInAreaSize', null], ['/cell/getInArea', 50], ['/cell/getInArea', 100]], $calls);
        $this->assertSame(120, CellLocation::query()->count());
        $tile = CellApiTile::query()->sole();
        $this->assertSame([120, 120, 120, 'completed_verified'], [$tile->expected_count, $tile->next_offset, $tile->unique_cells, $tile->status]);
    }

    public function test_a_tile_above_the_paging_limit_is_split_instead_of_paged(): void
    {
        config(['opencellid.area_fetch.max_paged_count' => 60]);
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 120));

        $this->fetch()->assertExitCode(0);

        $root = CellApiTile::query()->whereNull('parent_id')->sole();
        $this->assertSame('split', $root->status);
        $children = CellApiTile::query()->where('parent_id', $root->id)->get();
        $this->assertCount(4, $children);
        foreach ($children as $child) {
            $this->assertLessThan($root->area_m2, $child->area_m2);
        }
        $this->assertSame(120, CellLocation::query()->count());
        $this->assertSame(0, CellApiTile::query()->whereIn('status', ['pending', 'in_progress'])->count());
    }

    public function test_a_count_that_changes_while_paging_splits_the_tile(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 60));
        $this->countOverride = 90; // the count says 90, only 60 come back

        $this->fetch()->assertExitCode(0);

        $root = CellApiTile::query()->whereNull('parent_id')->sole();
        $this->assertSame('split', $root->status);
        $this->assertStringContainsString('Counted 90 but received 60', $root->last_error);
        $this->assertSame(60, CellLocation::query()->count());
    }

    public function test_at_the_smallest_tile_size_an_unstable_count_is_recorded_as_partial(): void
    {
        config(['opencellid.area_fetch.min_tile_km' => 5]);
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 60));
        $this->countOverride = 90;

        $this->fetch()->assertExitCode(0);

        $tile = CellApiTile::query()->sole();
        $this->assertSame('partial', $tile->status);
        $this->assertSame(60, $tile->unique_cells);
        $this->assertSame(60, CellLocation::query()->count());
    }

    public function test_repeated_records_across_pages_are_detected_and_stored_once(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 100));
        // The second page repeats ten cells from the first (results reordered between calls).
        $this->pageOverride[50] = [...array_slice($this->dataset, 0, 10), ...array_slice($this->dataset, 50, 40)];

        $this->fetch()->assertExitCode(0);

        // 90 unique of 100 counted: the result set moved, so the tile is split and its quadrants fetched afresh.
        $root = CellApiTile::query()->whereNull('parent_id')->sole();
        $this->assertSame([10, 90, 'split'], [$root->duplicate_rows, $root->unique_cells, $root->status]);
        $this->assertGreaterThanOrEqual(10, CellDatasetImport::query()->sole()->duplicate_rows);
        $this->assertSame(100, CellLocation::query()->count());
        $this->assertSame(100, CellLocation::query()->distinct()->count('cell_id'));
    }

    // --- budget, rate limit, resume --------------------------------------------------------------------------------

    public function test_the_budget_pauses_the_run_and_a_later_resume_continues_where_it_stopped(): void
    {
        // Budget 52: page 0 holds 50 (worst case) and costs 50, the count holds and costs 2, the next page cannot be held.
        config(['opencellid.api.daily_credit_limit' => 52, 'opencellid.api.credit_reserve' => 0]);
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 120));

        $this->fetch()->expectsOutputToContain('needs up to 50 credits but about 0 are estimated to remain')->assertExitCode(0);

        Http::assertSentCount(2);
        $run = CellDatasetImport::query()->sole();
        $this->assertSame('paused', $run->status);
        $tile = CellApiTile::query()->sole();
        $this->assertSame(['in_progress', 50, 120], [$tile->status, $tile->next_offset, $tile->expected_count]);

        // Same day: no budget, no request. Without --resume: refused.
        $this->fetch(['--resume' => true])->assertExitCode(0);
        Http::assertSentCount(2);
        $this->fetch()->expectsOutputToContain('--resume')->assertExitCode(1);

        // A day later: offset 50 (50 credits), then offset 100 would need another 50 of the 2 left.
        $this->travel(25)->hours();
        $this->fetch(['--resume' => true])->assertExitCode(0);
        Http::assertSentCount(3);
        $this->travel(25)->hours();
        $this->fetch(['--resume' => true])->assertExitCode(0);

        $this->assertSame([0, null, 50, 100], CellApiRequest::query()->where('status', 'settled')->orderBy('id')->get()->map(fn ($r) => $r->params['offset'] ?? null)->all());
        $run->refresh();
        $this->assertSame(['completed', 122, 120], [$run->status, $run->api_credits, $run->inserted_rows]);
        $this->assertSame(1, CellDatasetImport::query()->count());
        $this->assertSame(120, CellLocation::query()->count());
    }

    public function test_the_budget_is_never_exceeded_in_any_24_hour_window(): void
    {
        config(['opencellid.api.daily_credit_limit' => 120, 'opencellid.api.credit_reserve' => 0, 'opencellid.area_fetch.max_paged_count' => 1000]);
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 300));

        $this->fetch()->assertExitCode(0);
        $this->travel(12)->hours();
        $this->fetch(['--resume' => true])->assertExitCode(0);

        // Page 0 (50) + count (2) + page 50 (50) = 102; page 100 would need up to 50 more than the 18 left.
        $this->assertSame(3, CellApiRequest::query()->where('status', 'settled')->count());
        $this->assertLessThanOrEqual(120, (int) CellApiRequest::query()->sum('estimated_credits'));
    }

    public function test_max_credits_stops_before_a_request_that_could_exceed_it(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 120));

        $this->fetch(['--max-credits' => 49])->expectsOutputToContain('--max-credits')->assertExitCode(0);
        Http::assertNothingSent();

        $this->fetch(['--max-credits' => 51, '--resume' => true])->assertExitCode(0);
        Http::assertSentCount(1);
        $this->assertSame('paused', CellDatasetImport::query()->sole()->status);
    }

    public function test_the_provider_rate_limit_stops_at_once_and_cools_down(): void
    {
        config(['opencellid.api.rate_limit_cooldown_seconds' => 3600]);
        $this->queue = [[429, ['error' => 'Daily limit exceeded for your API key', 'code' => 7]]];

        $this->fetch()->expectsOutputToContain('daily limit')->assertExitCode(0);
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
        $this->assertSame('paused', CellDatasetImport::query()->sole()->status);

        $this->travel(30)->minutes();
        $this->fetch(['--resume' => true])->expectsOutputToContain('no requests before')->assertExitCode(0);
        Http::assertSentCount(1);

        $this->travel(31)->minutes();
        $this->fetch(['--resume' => true])->assertExitCode(0);
        Http::assertSentCount(2);
        $this->assertSame('completed', CellDatasetImport::query()->sole()->status);
    }

    public function test_dry_run_plans_without_requests_or_writes(): void
    {
        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'delhi-ncr', '--dry-run' => true])
            ->expectsOutputToContain('No request was made')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame(0, CellApiTile::query()->count());
        $this->assertSame(0, CellDatasetImport::query()->count());
    }

    public function test_nothing_is_requested_while_the_integration_is_disabled(): void
    {
        config(['opencellid.enabled' => false]);

        $this->fetch()->expectsOutputToContain('not configured')->assertExitCode(1);

        Http::assertNothingSent();
    }

    // --- idempotency and precedence ---------------------------------------------------------------------------------

    public function test_completed_tiles_are_not_queried_again_unless_forced(): void
    {
        $this->dataset = [$this->cell(1), $this->cell(2)];
        $this->fetch()->assertExitCode(0);

        $this->fetch()->assertExitCode(0);
        Http::assertSentCount(1);

        $this->fetch(['--force' => true])->assertExitCode(0);
        Http::assertSentCount(2);
        $last = CellDatasetImport::query()->latest('id')->first();
        $this->assertSame([0, 0, 2], [$last->inserted_rows, $last->updated_rows, $last->unchanged_rows]);
        $this->assertSame(2, CellLocation::query()->count());
    }

    public function test_an_export_record_is_never_replaced_by_an_api_record(): void
    {
        $export = $this->makeCell(['cell_id' => 900001, 'area_code' => 9001, 'latitude' => 28.60412, 'longitude' => 77.20321, 'sample_count' => 40]);
        $this->dataset = [$this->cell(1)];

        $this->fetch()->assertExitCode(0);

        $export->refresh();
        $this->assertSame(['export', 28.60412, 77.20321, 40], [$export->acquisition_method->value, $export->latitude, $export->longitude, $export->sample_count]);
        $this->assertNull($export->source_retrieved_at);
    }

    public function test_an_export_import_replaces_api_records_and_newer_api_answers_replace_older_ones(): void
    {
        $this->dataset = [$this->cell(1, ['samples' => 2])];
        $this->fetch()->assertExitCode(0);

        // A newer API answer with different values replaces the API record.
        $this->dataset = [$this->cell(1, ['samples' => 5])];
        $this->travel(1)->days();
        $this->fetch(['--force' => true])->assertExitCode(0);
        $api = CellLocation::query()->sole();
        $this->assertSame([5, 'area_api', '2026-11-07T10:00:00Z'], [$api->sample_count, $api->acquisition_method->value, $api->source_retrieved_at->toIso8601ZuluString()]);

        // The country export (full precision, timestamps) replaces it, even though its source date is older.
        $this->artisan('railverse:opencellid:import', ['--file' => $this->exportFile([$this->cellRow(['cell' => '900001', 'lat' => '28.60412', 'lon' => '77.20321', 'updated' => '1700000000'])])])->assertExitCode(0);
        $export = CellLocation::query()->sole();
        $this->assertSame(['export', 'export_as_delivered', null, 28.60412], [$export->acquisition_method->value, $export->coordinate_precision, $export->coordinate_decimals, $export->latitude]);
        $this->assertNull($export->source_retrieved_at);
        $this->assertNull($export->source_metadata);
    }

    public function test_a_single_lookup_can_be_stored_but_never_over_an_export_record(): void
    {
        $this->queue = [[200, $this->cell(7)]];
        $this->artisan('railverse:opencellid:lookup', ['--mcc' => 404, '--mnc' => 99, '--area' => 9001, '--cell' => 900007, '--store' => true])
            ->expectsOutputToContain('Stored in')->assertExitCode(0);
        $this->assertSame('cell_api', CellLocation::query()->sole()->acquisition_method->value);
        $this->assertSame(1, CellApiRequest::query()->where('endpoint', '/cell/get')->count());

        $this->makeCell(['cell_id' => 900008, 'area_code' => 9001]);
        $this->queue = [[200, $this->cell(8)]];
        $this->artisan('railverse:opencellid:lookup', ['--mcc' => 404, '--mnc' => 99, '--area' => 9001, '--cell' => 900008, '--store' => true])
            ->expectsOutputToContain('export record for this cell takes precedence')->assertExitCode(0);
        $this->assertSame('export', CellLocation::query()->where('cell_id', 900008)->sole()->acquisition_method->value);
    }

    // --- serving ----------------------------------------------------------------------------------------------------

    public function test_api_records_are_served_with_source_and_precision_and_caches_are_refreshed(): void
    {
        $this->makeCell(['cell_id' => 800001]);
        $this->getJson('/api/v1/cell-locations/statistics?region=test-one')->assertJsonPath('data.total_cells', 0);
        $this->dataset = [$this->cell(1)];

        $this->fetch()->assertExitCode(0);

        $this->getJson('/api/v1/cell-locations/statistics?region=test-one')
            ->assertJsonPath('data.total_cells', 1)
            ->assertJsonPath('data.by_acquisition', ['area_api' => 1])
            ->assertJsonPath('data.by_coordinate_precision', ['coarse_api_estimate' => 1]);
        $this->getJson('/api/v1/cell-locations?acquisition=area_api')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.acquisition_method', 'area_api')
            ->assertJsonPath('data.0.coordinate_precision', 'coarse_api_estimate')
            ->assertJsonPath('data.0.coordinate_uncertainty_m', 557)
            ->assertJsonPath('data.0.source_retrieved_at', '2026-11-06T10:00:00Z')
            ->assertJsonPath('data.0.source_updated_at', null);
        $this->assertStringContainsString('not a tower site', $this->getJson('/api/v1/cell-locations?acquisition=area_api')->json('data.0.precision_note'));
        $this->getJson('/api/v1/cell-locations?acquisition=export')->assertJsonCount(1, 'data')->assertJsonPath('data.0.precision_note', null);
        $this->getJson('/api/v1/cell-locations?acquisition=gps')->assertStatus(422);
        $this->getJson('/api/v1/cell-locations/regions')->assertOk()->assertJsonPath('meta.default_region', 'delhi-ncr');
    }

    public function test_admins_see_the_api_budget_report(): void
    {
        $this->dataset = array_map(fn ($i) => $this->cell($i), range(1, 60));
        $this->queue = [[500, 'oops']];
        $this->fetch()->assertExitCode(0);

        $this->getJson('/api/v1/admin/cell-imports/api-usage')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/admin/cell-imports/api-usage')->assertForbidden();

        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        $data = $this->getJson('/api/v1/admin/cell-imports/api-usage?region=test-one')->assertOk()->json('data');

        // One failed attempt (estimated 1), page 0 (50 cells), count (2), page 50 (10 cells).
        $this->assertSame(['requests' => 3, 'failed' => 1, 'results' => 60, 'estimated_credits' => 61, 'provider_credits' => null], $data['endpoints_last_24h']['/cell/getInArea']);
        $this->assertSame(2, $data['endpoints_today_utc']['/cell/getInAreaSize']['estimated_credits']);
        $this->assertSame(63, $data['estimated_used_last_24h']);
        $this->assertSame(4437, $data['estimated_remaining_budget']);
        $this->assertSame(1, $data['failed_requests_last_24h']);
        $this->assertSame(['completed_verified' => 1, 'completed_unverified' => 0, 'completed_with_tolerance_gap' => 0, 'completed_with_count_excess' => 0, 'partial_with_known_gap' => 0, 'partial' => 0, 'split' => 0, 'pending' => 0, 'failed' => 0, 'legacy_completed' => 0], $data['tiles']);
        $this->assertSame(60, $data['cells']['inserted']);
        $this->assertSame('2026-11-06T10:00:00Z', $data['last_successful_fetch']);
        $this->assertStringContainsString('ESTIMATES', $data['accounting_note']);
        $this->assertFalse($data['limit']['limit_confirmed']);
        $imports = $this->getJson('/api/v1/admin/cell-imports')->json('data');
        $this->assertSame(['api', 'area_api', 63], [$imports[0]['mode'], $imports[0]['acquisition_method'], $imports[0]['api_credits']]);

        $this->artisan('railverse:opencellid:status', ['--region' => 'test-one'])->expectsOutputToContain('credits are ESTIMATES unless confirmed on the dashboard')->assertExitCode(0);
    }
}
