<?php

namespace App\Domain\CellNetwork\Api;

/** Outcome of one fetch-area run (or a dry-run plan). */
class AreaFetchReport
{
    public ?int $importId = null;

    /** completed, paused (budget or rate limit), failed, dry_run or refused */
    public string $status = 'running';

    public ?string $message = null;

    public int $tilesPlanned = 0;

    public int $tilesCreated = 0;

    public int $tilesProcessed = 0;

    public int $tilesCompleted = 0;

    public int $tilesSplit = 0;

    public int $tilesFailed = 0;

    public int $tilesPartial = 0;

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

    public int $budgetRemaining = 0;

    /** @return array<string, int|array|null> cell_dataset_imports columns */
    public function counters(): array
    {
        return [
            'total_rows' => $this->cellsReturned,
            'processed_rows' => $this->cellsReturned,
            'inserted_rows' => $this->inserted,
            // Records already stored from the export are reported as unchanged: kept, not overwritten.
            'updated_rows' => $this->updated,
            'unchanged_rows' => $this->unchanged + $this->keptExport,
            'duplicate_rows' => $this->duplicates,
            'rejected_rows' => $this->rejected,
            'out_of_region_rows' => $this->outOfRegion,
            'rejection_counts' => $this->rejectedByCode ?: null,
            'api_requests' => $this->requests,
            'api_credits' => $this->credits,
            'api_failed_requests' => $this->failedRequests,
        ];
    }
}
