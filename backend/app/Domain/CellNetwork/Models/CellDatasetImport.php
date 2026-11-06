<?php

namespace App\Domain\CellNetwork\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One run of the import command over one export file. */
class CellDatasetImport extends Model
{
    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const FULL = 'full';

    public const DIFF = 'diff';

    /** API area collection run (acquisition_method area_api). */
    public const API = 'api';

    /** Waiting for API credits; continue with --resume. */
    public const PAUSED = 'paused';

    public const COUNTERS = ['total_rows', 'processed_rows', 'inserted_rows', 'updated_rows', 'unchanged_rows',
        'duplicate_rows', 'rejected_rows', 'out_of_region_rows'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'snapshot_date' => 'immutable_date',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            ...array_fill_keys(self::COUNTERS, 'integer'),
            'file_size_bytes' => 'integer',
            'rejection_counts' => 'array',
            'filters' => 'array',
            'api_requests' => 'integer',
            'api_credits' => 'integer',
            'api_failed_requests' => 'integer',
        ];
    }

    public function errors(): HasMany
    {
        return $this->hasMany(CellImportError::class, 'import_id');
    }
}
