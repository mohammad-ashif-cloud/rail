<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Import\CellImporter;
use App\Domain\CellNetwork\Import\InvalidExportException;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

#[Signature('railverse:opencellid:import
    {--file= : Downloaded export (.csv or .csv.gz); relative paths are resolved from the backend directory}
    {--region= : Region code from config/opencellid.php (default: OPENCELLID_DEFAULT_REGION)}
    {--mode=full : full (country/full export) or diff (daily change file)}
    {--snapshot-date= : Export date YYYY-MM-DD (default: from the file name, else the file date)}
    {--dry-run : Validate and report expected changes without writing anything}
    {--force : Re-import a file already imported, or apply a diff out of sequence}
    {--chunk-size= : Rows per database transaction}
    {--headerless : The file has no header row: use the documented column order}')]
#[Description('Import an OpenCelliD export into cell_locations for one region (docs/opencellid-data-import.md)')]
class OpenCellIdImport extends Command
{
    public function handle(CellImporter $importer, RegionRegistry $regions): int
    {
        $file = (string) $this->option('file');
        if ($file === '') {
            $this->error('Pass --file=path/to/export.csv(.gz). Exports are downloaded manually from https://opencellid.org/downloads.php.');

            return self::INVALID;
        }
        $path = preg_match('#^([A-Za-z]:[\\\\/]|/)#', $file) ? $file : base_path($file);
        $mode = (string) $this->option('mode');
        if (! in_array($mode, [CellDatasetImport::FULL, CellDatasetImport::DIFF], true)) {
            $this->error('--mode must be full or diff.');

            return self::INVALID;
        }
        try {
            $region = $this->option('region') ? $regions->get((string) $this->option('region')) : $regions->default();
            $date = $this->option('snapshot-date') ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('snapshot-date')) : null;
            if ($this->option('snapshot-date') && ! $date) {
                throw new InvalidArgumentException('--snapshot-date must be YYYY-MM-DD.');
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $chunk = $this->option('chunk-size') !== null ? (int) $this->option('chunk-size') : null;
        $dryRun = (bool) $this->option('dry-run');

        // One import at a time: two runs over the same region would race on the same identities.
        $lock = Cache::lock('opencellid:import', 4 * 3600);
        if (! $lock->get()) {
            $this->error('Another OpenCelliD import is running.');

            return self::FAILURE;
        }
        try {
            $this->info(sprintf('%s %s import of %s into %s%s', $dryRun ? 'Dry-run' : 'Starting', $mode, basename($path), $region->code, $dryRun ? ' (nothing is written)' : ''));
            $started = microtime(true);
            $report = $importer->import($path, $region, $mode, $date, $dryRun, (bool) $this->option('force'), $chunk,
                (bool) $this->option('headerless'), fn (string $m) => $this->line($m));
        } catch (InvalidExportException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        if ($report->status === 'skipped') {
            $this->warn($report->message);

            return self::SUCCESS;
        }

        $this->table(['', ''], [
            ['import id', $report->importId ?? '— (dry run)'],
            ['status', $report->status],
            ['snapshot date', ($report->snapshotDate?->toDateString() ?? '—')." (from {$report->snapshotBasis})"],
            ['sha-256', $report->checksum],
            ['rows read', number_format($report->total)],
            [$dryRun ? 'would insert' : 'inserted', number_format($report->inserted)],
            [$dryRun ? 'would update' : 'updated', number_format($report->updated)],
            ['unchanged', number_format($report->unchanged)],
            ['duplicates in file', number_format($report->duplicates)],
            ['outside region', number_format($report->outOfRegion)],
            ['rejected', number_format($report->rejected).($report->rejectedByCode ? ' ('.collect($report->rejectedByCode)->map(fn ($n, $c) => "{$c}: {$n}")->implode(', ').')' : '')],
        ]);
        $this->info(sprintf('Finished in %.1fs, peak memory %.0f MB.', microtime(true) - $started, memory_get_peak_usage(true) / 1048576));

        if ($report->status === CellDatasetImport::FAILED) {
            $this->error("Import failed: {$report->message}");
            $this->line('Completed chunks were kept (nothing is deleted). Fix the cause and run the same command again; it is safe to repeat.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
