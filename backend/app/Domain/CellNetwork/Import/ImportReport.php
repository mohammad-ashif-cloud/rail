<?php

namespace App\Domain\CellNetwork\Import;

use Carbon\CarbonImmutable;

/** Outcome of one import run (also for dry runs, which write nothing). */
class ImportReport
{
    public ?int $importId = null;

    public string $status = 'running';

    public ?string $message = null;

    public int $total = 0;

    public int $processed = 0;

    public int $inserted = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $duplicates = 0;

    public int $rejected = 0;

    public int $outOfRegion = 0;

    /** @var array<string, int> */
    public array $rejectedByCode = [];

    public function __construct(
        public readonly string $mode,
        public readonly string $regionCode,
        public readonly string $checksum,
        public readonly ?CarbonImmutable $snapshotDate,
        public readonly string $snapshotBasis,
        public readonly bool $dryRun,
    ) {}

    public function skip(string $message): self
    {
        $this->status = 'skipped';
        $this->message = $message;

        return $this;
    }

    /** @return array<string, int> column → value for cell_dataset_imports */
    public function counters(): array
    {
        return [
            'total_rows' => $this->total,
            'processed_rows' => $this->processed,
            'inserted_rows' => $this->inserted,
            'updated_rows' => $this->updated,
            'unchanged_rows' => $this->unchanged,
            'duplicate_rows' => $this->duplicates,
            'rejected_rows' => $this->rejected,
            'out_of_region_rows' => $this->outOfRegion,
            'rejection_counts' => $this->rejectedByCode === [] ? null : $this->rejectedByCode,
        ];
    }
}
