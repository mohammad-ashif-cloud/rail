<?php

namespace App\Domain\CellNetwork\Api;

/**
 * Outcome of one fetch-area invocation (or a dry-run plan).
 *
 * The public counters cover THIS INVOCATION only. A resumed run started from the run's saved totals (`runBase`);
 * `runTotals()` adds both, and that is what is saved on the run (cell_dataset_imports). The two are never mixed.
 */
class AreaFetchReport
{
    private const KEYS = ['requests', 'credits', 'failed_requests', 'cells_returned', 'inserted', 'updated', 'unchanged',
        'kept_export', 'duplicates', 'rejected', 'out_of_region'];

    public ?int $importId = null;

    /** completed, paused (budget or rate limit), failed, dry_run or refused */
    public string $status = 'running';

    public ?string $message = null;

    public int $tilesPlanned = 0;

    public int $tilesCreated = 0;

    public int $tilesProcessed = 0;

    /** Counted and exactly matched (the only independently verified state). */
    public int $tilesVerified = 0;

    /** Finished on a short first page without a count. */
    public int $tilesUnverified = 0;

    public int $tilesToleranceGap = 0;

    public int $toleranceGapCells = 0;

    public int $tilesCountExcess = 0;

    public int $countExcessCells = 0;

    /** Dry run: root tiles already in a terminal state. */
    public int $tilesTerminal = 0;

    public int $tilesSplit = 0;

    public int $tilesFailed = 0;

    public int $tilesPartial = 0;

    public int $tilesKnownGap = 0;

    public int $knownGapCells = 0;

    public int $tilesRefreshQueued = 0;

    public int $requests = 0;

    public int $credits = 0;

    public int $failedRequests = 0;

    public int $cellsReturned = 0;

    public int $inserted = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $keptExport = 0;

    public int $duplicates = 0;

    public int $rejected = 0;

    public int $outOfRegion = 0;

    /** @var array<string, int> */
    public array $rejectedByCode = [];

    /** @var array<string, int> the run's totals before this invocation (KEYS) */
    public array $runBase = [];

    /** @var array<string, int> rejection counts saved on the run before this invocation */
    public array $runBaseRejectedByCode = [];

    /** @var array<string, int> tiles of this grid by status, after the invocation */
    public array $tilesByStatus = [];

    public int $budgetRemaining = 0;

    /** @return array<string, int> this invocation, keyed like runTotals() */
    public function invocation(): array
    {
        return [
            'requests' => $this->requests,
            'credits' => $this->credits,
            'failed_requests' => $this->failedRequests,
            'cells_returned' => $this->cellsReturned,
            'inserted' => $this->inserted,
            'updated' => $this->updated,
            'unchanged' => $this->unchanged,
            'kept_export' => $this->keptExport,
            'duplicates' => $this->duplicates,
            'rejected' => $this->rejected,
            'out_of_region' => $this->outOfRegion,
        ];
    }

    /** @return array<string, int> the whole run: saved totals before this invocation + this invocation */
    public function runTotals(): array
    {
        $invocation = $this->invocation();

        return array_combine(self::KEYS, array_map(fn ($k) => (int) ($this->runBase[$k] ?? 0) + $invocation[$k], self::KEYS));
    }

    /** @return array<string, int|array|null> cell_dataset_imports columns (run totals) */
    public function counters(): array
    {
        $run = $this->runTotals();
        $rejections = $this->runBaseRejectedByCode;
        foreach ($this->rejectedByCode as $code => $n) {
            $rejections[$code] = ($rejections[$code] ?? 0) + $n;
        }

        return [
            'total_rows' => $run['cells_returned'],
            'processed_rows' => $run['cells_returned'],
            'inserted_rows' => $run['inserted'],
            'updated_rows' => $run['updated'],
            // Records already stored from the export are reported as unchanged: kept, not overwritten.
            'unchanged_rows' => $run['unchanged'] + $run['kept_export'],
            'duplicate_rows' => $run['duplicates'],
            'rejected_rows' => $run['rejected'],
            'out_of_region_rows' => $run['out_of_region'],
            'rejection_counts' => $rejections ?: null,
            'api_requests' => $run['requests'],
            'api_credits' => $run['credits'],
            'api_failed_requests' => $run['failed_requests'],
        ];
    }
}
