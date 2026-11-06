<?php

namespace App\Domain\CellNetwork\Import;

use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellImportError;
use App\Domain\CellNetwork\Regions\Region;
use App\Domain\CellNetwork\Services\CellCache;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Imports one OpenCelliD export into `cell_locations` for one region (docs/opencellid-data-import.md).
 *
 * - Streams the file and writes it in chunks; memory stays flat however large the export is.
 * - Never deletes: a full export only adds and refreshes records, a daily diff is applied as upserts (the docs do not
 *   describe deletions in diff files, so none are inferred). A failed run leaves earlier, complete chunks in place
 *   and is safe to repeat.
 * - A file that was already imported successfully (same SHA-256, region and source) is skipped unless forced.
 * - A diff must directly follow the last imported snapshot; a gap asks for a fresh full export.
 */
class CellImporter
{
    public function __construct(
        private readonly RowValidator $validator,
        private readonly CellLocationWriter $writer,
        private readonly CellCache $cache,
    ) {}

    /**
     * @param  'full'|'diff'  $mode
     * @param  Closure(string): void|null  $progress
     */
    public function import(
        string $path,
        Region $region,
        string $mode = CellDatasetImport::FULL,
        ?CarbonImmutable $snapshotDate = null,
        bool $dryRun = false,
        bool $force = false,
        ?int $chunkSize = null,
        bool $headerless = false,
        ?Closure $progress = null,
    ): ImportReport {
        $progress ??= fn () => null;
        $chunkSize = max(1, $chunkSize ?? (int) config('opencellid.import.chunk_size'));
        $source = (string) config('opencellid.source');
        if (! is_file($path)) {
            throw new InvalidExportException("Export file not found: {$path}");
        }
        $checksum = hash_file('sha256', $path);
        [$snapshotDate, $snapshotBasis] = $this->snapshotDate($path, $snapshotDate);

        $report = new ImportReport($mode, $region->code, $checksum, $snapshotDate, $snapshotBasis, $dryRun);

        $previous = CellDatasetImport::query()
            ->where(['source' => $source, 'region_code' => $region->code, 'file_checksum' => $checksum, 'status' => CellDatasetImport::COMPLETED])
            ->latest('id')->first();
        if ($previous && ! $force) {
            return $report->skip("This file was already imported successfully (import #{$previous->id}). Use --force to import it again.");
        }
        if ($mode === CellDatasetImport::DIFF) {
            $this->checkDiffSequence($source, $region, $snapshotDate, $force);
        }

        $import = null;
        if (! $dryRun) {
            $import = CellDatasetImport::query()->create([
                'source' => $source,
                'region_code' => $region->code,
                'mode' => $mode,
                'snapshot_date' => $snapshotDate,
                'original_filename' => basename($path),
                'stored_path' => $this->preserve($path, $region, $checksum, $snapshotDate),
                'file_checksum' => $checksum,
                'file_size_bytes' => filesize($path),
                'status' => CellDatasetImport::RUNNING,
                'started_at' => now(),
            ]);
            $report->importId = $import->id;
        }

        try {
            $this->process($path, $headerless, $region, $source, $import, $report, $chunkSize, $dryRun, $progress);
        } catch (Throwable $e) {
            $import?->update([...$report->counters(), 'status' => CellDatasetImport::FAILED, 'completed_at' => now(),
                'error_summary' => mb_substr($e->getMessage(), 0, 2000)]);
            $report->status = CellDatasetImport::FAILED;
            $report->message = $e->getMessage();
            // Chunks written before the failure are complete and valid; serve them.
            if (! $dryRun && ($report->inserted + $report->updated) > 0) {
                $this->cache->invalidate();
            }

            return $report;
        }

        $import?->update([...$report->counters(), 'status' => CellDatasetImport::COMPLETED, 'completed_at' => now(),
            'error_summary' => $report->rejected > 0 ? $this->errorSummary($report) : null]);
        $report->status = $dryRun ? 'dry_run' : CellDatasetImport::COMPLETED;
        if (! $dryRun) {
            $this->cache->invalidate();
        }

        return $report;
    }

    private function process(string $path, bool $headerless, Region $region, string $source, ?CellDatasetImport $import,
        ImportReport $report, int $chunkSize, bool $dryRun, Closure $progress): void
    {
        $chunk = [];
        $errors = [];
        // identity → source update timestamp of the copy kept, for duplicates inside this file.
        $seen = [];
        $maxErrors = (int) config('opencellid.import.max_stored_errors');

        $flush = function () use (&$chunk, &$errors, $source, $region, $import, $report, $dryRun, $progress) {
            if ($chunk !== []) {
                $counts = $this->writer->write($chunk, $source, $region->code, $import?->id, $dryRun);
                $report->inserted += $counts['inserted'];
                $report->updated += $counts['updated'];
                $report->unchanged += $counts['unchanged'];
                $chunk = [];
            }
            if ($errors !== [] && $import) {
                CellImportError::query()->insert($errors);
            }
            $errors = [];
            // Counters are saved as the import goes, so a crash still shows how far it got.
            $import?->update($report->counters());
            $progress(sprintf('  %s rows read, %s in region, %s rejected', number_format($report->total),
                number_format($report->inserted + $report->updated + $report->unchanged), number_format($report->rejected)));
        };

        foreach ((new ExportReader($path, $headerless))->rows() as $row) {
            $report->total++;
            $report->processed++;
            $result = isset($row['error'])
                ? ['error' => 'column_count', 'message' => $row['error']]
                : $this->validator->validate($row['values']);

            if (isset($result['error'])) {
                $report->rejected++;
                $report->rejectedByCode[$result['error']] = ($report->rejectedByCode[$result['error']] ?? 0) + 1;
                if ($import && $report->rejected <= $maxErrors) {
                    $errors[] = [
                        'import_id' => $import->id,
                        'source_row_number' => $row['line'],
                        'error_code' => $result['error'],
                        'error_message' => mb_substr($result['message'], 0, 250),
                        'raw_record' => mb_substr(json_encode($row['raw'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 2000),
                        'created_at' => now(),
                    ];
                }
            } else {
                $record = $result['record'];
                if (! $region->contains($record['latitude'], $record['longitude'])) {
                    $report->outOfRegion++;
                } else {
                    $identity = RowValidator::identity($record);
                    $updated = $record['source_updated_at']?->getTimestamp() ?? -1;
                    $repeat = array_key_exists($identity, $seen);
                    if ($repeat) {
                        $report->duplicates++;
                    }
                    // Keep the newest copy; an older or equal repeat is dropped.
                    if (! $repeat || $updated > $seen[$identity]) {
                        $seen[$identity] = $updated;
                        $chunk[$identity] = $record;
                    }
                }
            }

            if (count($chunk) >= $chunkSize || count($errors) >= $chunkSize) {
                $flush();
            }
        }
        $flush();
    }

    /** A diff applies on top of the snapshot before it: refuse gaps and replays unless forced. */
    private function checkDiffSequence(string $source, Region $region, ?CarbonImmutable $date, bool $force): void
    {
        if ($date === null) {
            throw new InvalidExportException('A daily diff needs its date: pass --snapshot-date=YYYY-MM-DD.');
        }
        $last = CellDatasetImport::query()
            ->where(['source' => $source, 'region_code' => $region->code, 'status' => CellDatasetImport::COMPLETED])
            ->whereNotNull('snapshot_date')
            ->orderByDesc('snapshot_date')->first();
        if ($last === null) {
            throw new InvalidExportException("No completed import for {$region->code} yet: import a full or country export before applying daily diffs.");
        }
        if ($force) {
            return;
        }
        if ($date->lte($last->snapshot_date)) {
            throw new InvalidExportException("The data is already at {$last->snapshot_date->toDateString()}; this diff ({$date->toDateString()}) is not newer. Use --force to re-apply it.");
        }
        $expected = $last->snapshot_date->addDay();
        if ($date->gt($expected)) {
            throw new InvalidExportException("Daily diffs from {$expected->toDateString()} to {$date->subDay()->toDateString()} are missing. Import them in order, or import a fresh full export (full refresh required).");
        }
    }

    /** @return array{0: ?CarbonImmutable, 1: string} */
    private function snapshotDate(string $path, ?CarbonImmutable $given): array
    {
        if ($given) {
            return [$given->startOfDay(), 'option'];
        }
        if (preg_match('/(20\d{2})-?(0[1-9]|1[0-2])-?(0[1-9]|[12]\d|3[01])/', basename($path), $m)) {
            return [CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]), 'filename'];
        }

        // The day the file was downloaded; exports are generated daily by 02:00 GMT.
        return [CarbonImmutable::createFromTimestampUTC(filemtime($path))->startOfDay(), 'file_modified'];
    }

    /** Copies the raw export into storage/app/private/<raw_path>/<region>/ once, as the source snapshot. */
    private function preserve(string $path, Region $region, string $checksum, ?CarbonImmutable $date): string
    {
        $disk = Storage::disk('local');
        $relative = trim((string) config('opencellid.import.raw_path'), '/')."/{$region->code}/"
            .($date?->format('Ymd') ?? 'undated').'-'.substr($checksum, 0, 12).'-'.basename($path);
        if (realpath($path) !== realpath($disk->path($relative)) && ! $disk->exists($relative)) {
            $stream = fopen($path, 'rb');
            $disk->writeStream($relative, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $relative;
    }

    private function errorSummary(ImportReport $report): string
    {
        arsort($report->rejectedByCode);

        return 'Rejected rows by reason: '.collect($report->rejectedByCode)->map(fn ($n, $code) => "{$code}={$n}")->implode(', ');
    }
}
