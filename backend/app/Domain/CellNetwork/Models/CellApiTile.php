<?php

namespace App\Domain\CellNetwork\Models;

use Illuminate\Database\Eloquent\Model;

/** One bounding box queried through cell/getInArea, with its resumable progress. */
class CellApiTile extends Model
{
    public const PENDING = 'pending';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    /** Paged to the end at the smallest tile size, but fewer unique cells than counted (beyond tolerance). */
    public const PARTIAL = 'partial';

    public const SPLIT = 'split';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'min_lat' => 'float',
            'min_lng' => 'float',
            'max_lat' => 'float',
            'max_lng' => 'float',
            'area_m2' => 'integer',
            'expected_count' => 'integer',
            'next_offset' => 'integer',
            'fetched_rows' => 'integer',
            'unique_cells' => 'integer',
            'duplicate_rows' => 'integer',
            'credits_used' => 'integer',
            'failures' => 'integer',
            'last_fetched_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return array{min_lat: float, min_lng: float, max_lat: float, max_lng: float} */
    public function box(): array
    {
        return ['min_lat' => $this->min_lat, 'min_lng' => $this->min_lng, 'max_lat' => $this->max_lat, 'max_lng' => $this->max_lng];
    }

    /** @return array<string, true> */
    public function seen(): array
    {
        return $this->seen_identities ? array_fill_keys(explode(',', $this->seen_identities), true) : [];
    }
}
