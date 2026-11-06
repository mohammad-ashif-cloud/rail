<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Import\CellImporter;
use App\Domain\CellNetwork\Import\CellLocationWriter;
use App\Domain\CellNetwork\Import\InvalidExportException;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellImportError;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\Region;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsCellFixtures;
use Tests\TestCase;

class CellImportTest extends TestCase
{
    use BuildsCellFixtures, RefreshDatabase;

    private Region $region;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'UTC'));
        $this->region = app(RegionRegistry::class)->get('delhi-ncr');
    }

    protected function tearDown(): void
    {
        $this->cleanUpExportFiles();
        parent::tearDown();
    }

    private function import(string $path, array $options = [])
    {
        return app(CellImporter::class)->import($path, $options['region'] ?? $this->region, ...array_diff_key($options, ['region' => true]));
    }

    public function test_it_imports_rows_and_maps_source_fields(): void
    {
        $path = $this->exportFile([
            $this->cellRow(),
            $this->cellRow(['radio' => 'umts', 'cell' => '900002', 'unit' => '301', 'samples' => '1', 'range' => '25000']),
        ], name: 'india-2026-11-05.csv');

        $report = $this->import($path);

        $this->assertSame('completed', $report->status);
        $this->assertSame(2, $report->inserted);
        $lte = CellLocation::query()->where('cell_id', 900001)->sole();
        $this->assertSame('LTE', $lte->radio_type->value);
        $this->assertSame(99, $lte->mnc);          // net → MNC
        $this->assertSame(9001, $lte->area_code);  // area → TAC for LTE
        $this->assertSame(7, $lte->unit);          // unit kept as delivered (PCI for LTE)
        $this->assertNull($lte->average_signal);   // deprecated, always 0: not stored as a measurement
        $this->assertSame(1000, $lte->estimated_range_m);
        $this->assertSame(12, $lte->sample_count);
        $this->assertSame('high', $lte->quality->value);
        $this->assertSame('2025-10-09T08:53:20Z', $lte->source_updated_at->toIso8601ZuluString());
        $this->assertSame('delhi-ncr', $lte->region_code);
        $this->assertSame('opencellid', $lte->source);
        $umts = CellLocation::query()->where('cell_id', 900002)->sole();
        $this->assertSame('UMTS', $umts->radio_type->value);
        $this->assertSame('low', $umts->quality->value);

        $import = CellDatasetImport::query()->sole();
        $this->assertSame('completed', $import->status);
        $this->assertSame('2026-11-05', $import->snapshot_date->toDateString());
        $this->assertSame(hash_file('sha256', $path), $import->file_checksum);
        $this->assertSame(2, $import->inserted_rows);
        $this->assertSame($import->id, $lte->last_import_id);
        // The raw export is preserved as the source snapshot.
        Storage::disk('local')->assertExists($import->stored_path);
        $this->assertStringStartsWith('cell-data/raw/delhi-ncr/20261105-', $import->stored_path);
    }

    public function test_columns_are_matched_by_header_name_in_any_order(): void
    {
        $columns = ['lat', 'extra_column', 'cell', 'lon', 'area', 'net', 'mcc', 'radio', 'updated', 'samples', 'range'];
        $path = $this->exportFile([$this->cellRow(['extra_column' => 'x'])], $columns);

        $report = $this->import($path);

        $this->assertSame(1, $report->inserted);
        $cell = CellLocation::query()->sole();
        $this->assertSame(28.6139, $cell->latitude);
        $this->assertSame(77.209, $cell->longitude);
        $this->assertSame(900001, $cell->cell_id);
    }

    public function test_missing_required_headers_fail_the_import_without_writing_cells(): void
    {
        $path = $this->exportFile([$this->cellRow()], ['radio', 'mcc', 'net', 'area', 'cell', 'lon']);

        $report = $this->import($path);

        $this->assertSame('failed', $report->status);
        $this->assertStringContainsString('Missing required columns: lat', $report->message);
        $this->assertSame(0, CellLocation::query()->count());
        $import = CellDatasetImport::query()->sole();
        $this->assertSame('failed', $import->status);
        $this->assertStringContainsString('lat', $import->error_summary);
    }

    public function test_a_headerless_file_needs_the_explicit_flag(): void
    {
        $path = $this->exportFile([$this->cellRow()], header: false);

        $report = $this->import($path);
        $this->assertSame('failed', $report->status);
        $this->assertStringContainsString('--headerless', $report->message);

        $report = $this->import($path, ['headerless' => true]);
        $this->assertSame('completed', $report->status);
        $this->assertSame(1, CellLocation::query()->count());
    }

    public function test_gzip_exports_are_streamed_directly(): void
    {
        $path = $this->exportFile([$this->cellRow()], name: 'cell_towers_diff-2026110600.csv.gz', gzip: true);

        $report = $this->import($path);

        $this->assertSame(1, $report->inserted);
    }

    public function test_missing_optional_fields_stay_null_and_are_labelled_unknown(): void
    {
        $path = $this->exportFile([$this->cellRow(['unit' => '', 'range' => '', 'samples' => '', 'changeable' => '', 'created' => '', 'updated' => '', 'averageSignal' => ''])]);

        $this->import($path);

        $cell = CellLocation::query()->sole();
        $this->assertNull($cell->unit);
        $this->assertNull($cell->estimated_range_m);
        $this->assertNull($cell->sample_count);
        $this->assertNull($cell->source_updated_at);
        $this->assertSame('unknown', $cell->quality->value);
    }

    public function test_invalid_rows_are_rejected_with_reasons_and_kept_for_review(): void
    {
        $path = $this->exportFile([
            $this->cellRow(['cell' => '900001']),
            $this->cellRow(['cell' => '900002', 'lat' => '', 'lon' => '77.2']),
            $this->cellRow(['cell' => '900003', 'lat' => '0', 'lon' => '0']),
            $this->cellRow(['cell' => '900004', 'lat' => '95']),
            $this->cellRow(['cell' => '900005', 'radio' => 'WIFI']),
            $this->cellRow(['cell' => '900006', 'mcc' => '1']),
            $this->cellRow(['cell' => '900007', 'net' => '-1']),
            $this->cellRow(['cell' => '900008', 'radio' => 'GSM', 'cell' => '70000']),
            $this->cellRow(['cell' => '900009', 'area' => '70000']),
            $this->cellRow(['cell' => '900010', 'updated' => '99999999999']),
            $this->cellRow(['cell' => 'abc']),
        ]);

        $report = $this->import($path);

        $this->assertSame(1, $report->inserted);
        $this->assertSame(10, $report->rejected);
        $byCode = $report->rejectedByCode;
        ksort($byCode);
        $this->assertSame(['invalid_area' => 1, 'invalid_cell' => 2, 'invalid_coordinates' => 3, 'invalid_mcc' => 1, 'invalid_mnc' => 1,
            'invalid_radio' => 1, 'invalid_timestamp' => 1], $byCode);
        $this->assertSame(10, CellImportError::query()->count());
        $error = CellImportError::query()->where('error_code', 'invalid_radio')->sole();
        $this->assertSame(6, $error->source_row_number); // line 6 of the file (line 1 is the header)
        $this->assertContains('WIFI', json_decode($error->raw_record, true));
        $import = CellDatasetImport::query()->sole();
        $this->assertSame(3, $import->rejection_counts['invalid_coordinates']);
        $this->assertStringContainsString('invalid_coordinates=3', $import->error_summary);
    }

    public function test_duplicate_identities_in_one_file_keep_the_newest_copy(): void
    {
        $path = $this->exportFile([
            $this->cellRow(['updated' => '1750000000', 'samples' => '3']),
            $this->cellRow(['updated' => '1760000000', 'samples' => '40']),
            $this->cellRow(['updated' => '1740000000', 'samples' => '1']),
        ]);

        $report = $this->import($path);

        $this->assertSame(2, $report->duplicates);
        $this->assertSame(40, CellLocation::query()->sole()->sample_count);
    }

    public function test_repeating_an_import_is_idempotent(): void
    {
        $path = $this->exportFile([$this->cellRow(), $this->cellRow(['cell' => '900002'])]);
        $this->import($path);

        $again = $this->import($path);
        $this->assertSame('skipped', $again->status);
        $this->assertStringContainsString('already imported', $again->message);

        $forced = $this->import($path, ['force' => true]);
        $this->assertSame('completed', $forced->status);
        $this->assertSame(0, $forced->inserted);
        $this->assertSame(0, $forced->updated);
        $this->assertSame(2, $forced->unchanged);
        $this->assertSame(2, CellLocation::query()->count());
        // Unchanged records are still marked as present in the latest snapshot.
        $this->assertSame([$forced->importId], CellLocation::query()->distinct()->pluck('last_import_id')->all());
    }

    public function test_newer_source_data_updates_and_older_data_never_overwrites(): void
    {
        $this->import($this->exportFile([$this->cellRow(['updated' => '1760000000', 'samples' => '12'])]));

        $newer = $this->import($this->exportFile([$this->cellRow(['updated' => '1761000000', 'samples' => '15'])]));
        $this->assertSame(1, $newer->updated);
        $this->assertSame(15, CellLocation::query()->sole()->sample_count);

        $older = $this->import($this->exportFile([$this->cellRow(['updated' => '1700000000', 'samples' => '2'])]));
        $this->assertSame(1, $older->unchanged);
        $this->assertSame(15, CellLocation::query()->sole()->sample_count);
    }

    public function test_only_rows_inside_the_region_are_imported(): void
    {
        $path = $this->exportFile([
            $this->cellRow(['cell' => '900001', 'lat' => '28.4595', 'lon' => '77.0266']), // inside the pilot box
            $this->cellRow(['cell' => '900002', 'lat' => '19.0760', 'lon' => '72.8777']), // far outside
            $this->cellRow(['cell' => '900003', 'lat' => '29.3000', 'lon' => '77.0000']), // just north of the box
        ]);

        $report = $this->import($path);

        $this->assertSame(1, $report->inserted);
        $this->assertSame(2, $report->outOfRegion);
        $this->assertSame([900001], CellLocation::query()->pluck('cell_id')->all());
    }

    public function test_a_region_polygon_refines_the_bounding_box(): void
    {
        // A triangle over the western half of the box.
        $region = new Region('test-west', 'Test West', ['min_lat' => 28.0, 'max_lat' => 29.2, 'min_lng' => 76.4, 'max_lng' => 77.8],
            [[76.4, 28.0], [77.1, 28.0], [76.4, 29.2], [76.4, 28.0]]);
        $path = $this->exportFile([
            $this->cellRow(['cell' => '900001', 'lat' => '28.2', 'lon' => '76.6']),
            $this->cellRow(['cell' => '900002', 'lat' => '28.9', 'lon' => '77.6']),
        ]);

        $report = $this->import($path, ['region' => $region]);

        $this->assertSame(1, $report->inserted);
        $this->assertSame(1, $report->outOfRegion);
        $this->assertSame('test-west', CellLocation::query()->sole()->region_code);
    }

    public function test_dry_run_reports_expected_changes_and_writes_nothing(): void
    {
        $this->makeCell(['cell_id' => 900001, 'sample_count' => 5, 'source_updated_at' => CarbonImmutable::createFromTimestampUTC(1750000000)]);
        $path = $this->exportFile([
            $this->cellRow(['cell' => '900001']),
            $this->cellRow(['cell' => '900002']),
            $this->cellRow(['cell' => '900003', 'lat' => 'x']),
            $this->cellRow(['cell' => '900004', 'lat' => '12.0']),
        ]);
        Cache::forever('cells:version', 7);

        $report = $this->import($path, ['dryRun' => true]);

        $this->assertSame('dry_run', $report->status);
        $this->assertSame([1, 1, 1, 1], [$report->inserted, $report->updated, $report->rejected, $report->outOfRegion]);
        $this->assertSame(1, CellLocation::query()->count());
        $this->assertSame(5, CellLocation::query()->sole()->sample_count);
        $this->assertSame(0, CellDatasetImport::query()->count());
        $this->assertSame(0, CellImportError::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(7, Cache::get('cells:version'));
    }

    public function test_a_failed_import_keeps_completed_chunks_and_a_rerun_recovers(): void
    {
        $this->makeCell(['cell_id' => 800001, 'region_code' => 'delhi-ncr']);
        $rows = array_map(fn ($i) => $this->cellRow(['cell' => (string) (900000 + $i)]), range(1, 6));
        $path = $this->exportFile($rows);
        $this->app->instance(CellLocationWriter::class, new class extends CellLocationWriter
        {
            private int $calls = 0;

            public function write(array $records, string $source, string $regionCode, ?int $importId, bool $dryRun): array
            {
                if (++$this->calls === 2) {
                    throw new RuntimeException('Simulated database outage');
                }

                return parent::write($records, $source, $regionCode, $importId, $dryRun);
            }
        });

        $failed = $this->import($path, ['chunkSize' => 2]);

        $this->assertSame('failed', $failed->status);
        $import = CellDatasetImport::query()->sole();
        $this->assertSame('failed', $import->status);
        $this->assertSame('Simulated database outage', $import->error_summary);
        // The first chunk is in; nothing that existed before was deleted.
        $this->assertSame([800001, 900001, 900002], CellLocation::query()->orderBy('cell_id')->pluck('cell_id')->all());

        $this->app->forgetInstance(CellLocationWriter::class);
        $this->app->forgetInstance(CellImporter::class);
        $retry = $this->import($path, ['chunkSize' => 2]);

        $this->assertSame('completed', $retry->status);
        $this->assertSame(4, $retry->inserted);
        $this->assertSame(2, $retry->unchanged);
        $this->assertSame(7, CellLocation::query()->count());
    }

    public function test_daily_diffs_must_follow_the_last_snapshot(): void
    {
        $diff = fn (string $date, array $row = []) => $this->exportFile([$this->cellRow($row)], name: "cell_towers_diff-{$date}.csv.gz", gzip: true);

        try {
            $this->import($diff('2026-11-05'), ['mode' => 'diff']);
            $this->fail('A diff without a base snapshot must be refused.');
        } catch (InvalidExportException $e) {
            $this->assertStringContainsString('import a full or country export', $e->getMessage());
        }

        $this->import($this->exportFile([$this->cellRow()], name: 'india-2026-11-04.csv'));

        $next = $this->import($diff('2026-11-05', ['samples' => '20', 'updated' => '1761000000']), ['mode' => 'diff']);
        $this->assertSame('completed', $next->status);
        $this->assertSame(1, $next->updated);

        try {
            $this->import($diff('2026-11-08', ['cell' => '900002']), ['mode' => 'diff']);
            $this->fail('A gap must be refused.');
        } catch (InvalidExportException $e) {
            $this->assertStringContainsString('2026-11-06 to 2026-11-07 are missing', $e->getMessage());
            $this->assertStringContainsString('full refresh required', $e->getMessage());
        }

        try {
            $this->import($diff('2026-11-05', ['cell' => '900003']), ['mode' => 'diff']);
            $this->fail('A replayed diff must be refused.');
        } catch (InvalidExportException $e) {
            $this->assertStringContainsString('not newer', $e->getMessage());
        }

        $forced = $this->import($diff('2026-11-08', ['cell' => '900002']), ['mode' => 'diff', 'force' => true]);
        $this->assertSame('completed', $forced->status);
        $this->assertSame(2, CellLocation::query()->count());
    }

    public function test_diffs_never_delete_records_missing_from_them(): void
    {
        $this->import($this->exportFile([$this->cellRow(), $this->cellRow(['cell' => '900002'])], name: 'india-2026-11-04.csv'));

        $this->import($this->exportFile([$this->cellRow(['cell' => '900003'])], name: 'cell_towers_diff-2026-11-05.csv'), ['mode' => 'diff']);

        $this->assertSame(3, CellLocation::query()->count());
    }

    public function test_large_exports_are_streamed_in_chunks_with_flat_memory(): void
    {
        $rows = [];
        for ($i = 0; $i < 40000; $i++) {
            // 1 in 10 inside the region; the rest elsewhere in India.
            $inside = $i % 10 === 0;
            $rows[] = $this->cellRow([
                'cell' => (string) (9_000_000 + $i),
                'lat' => $inside ? (string) (28.1 + ($i % 1000) / 1000) : '19.0760',
                'lon' => $inside ? (string) (76.5 + ($i % 997) / 1000) : '72.8777',
            ]);
        }
        $path = $this->exportFile($rows);
        unset($rows);
        $spy = new class extends CellLocationWriter
        {
            public int $writes = 0;

            public function write(array $records, string $source, string $regionCode, ?int $importId, bool $dryRun): array
            {
                $this->writes++;

                return parent::write($records, $source, $regionCode, $importId, $dryRun);
            }
        };
        $this->app->instance(CellLocationWriter::class, $spy);

        gc_collect_cycles();
        $before = memory_get_usage();
        $report = $this->import($path, ['chunkSize' => 500]);
        $growth = memory_get_usage() - $before;

        $this->assertSame(40000, $report->total);
        $this->assertSame(4000, $report->inserted);
        $this->assertSame(36000, $report->outOfRegion);
        $this->assertSame(8, $spy->writes);
        $this->assertSame(4000, CellLocation::query()->count());
        // The file is never held in memory (it is several MB); only the identity map of in-region rows is.
        $this->assertLessThan(8 * 1024 * 1024, $growth);
    }

    public function test_the_import_command_reports_and_validates_options(): void
    {
        $path = $this->exportFile([$this->cellRow(), $this->cellRow(['cell' => '900002', 'lat' => '12.0'])]);

        $this->artisan('railverse:opencellid:import', ['--file' => $path, '--dry-run' => true])
            ->expectsOutputToContain('nothing is written')
            ->expectsOutputToContain('would insert')
            ->assertExitCode(0);
        $this->assertSame(0, CellLocation::query()->count());

        $this->artisan('railverse:opencellid:import', ['--file' => $path])->assertExitCode(0);
        $this->assertSame(1, CellLocation::query()->count());

        $this->artisan('railverse:opencellid:import', ['--file' => $path])->expectsOutputToContain('already imported')->assertExitCode(0);
        $this->artisan('railverse:opencellid:import', ['--file' => $path, '--mode' => 'weekly'])->assertExitCode(2);
        $this->artisan('railverse:opencellid:import', ['--file' => $path, '--region' => 'atlantis'])->expectsOutputToContain('Unknown region')->assertExitCode(2);
        $this->artisan('railverse:opencellid:import', [])->assertExitCode(2);
        $this->artisan('railverse:opencellid:status')->expectsOutputToContain('Recent imports')->assertExitCode(0);
    }
}
