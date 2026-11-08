<?php

namespace App\Domain\CellNetwork\Models;

use App\Domain\CellNetwork\Enums\TileStatus;
use Illuminate\Database\Eloquent\Model;

/** One bounding box queried through cell/getInArea, with its resumable progress. */
class CellApiTile extends Model
{
    // Statuses: see App\Domain\CellNetwork\Enums\TileStatus for their meaning. `status` is stored as a plain string.
    public const PENDING = TileStatus::Pending->value;

    public const IN_PROGRESS = TileStatus::InProgress->value;

    public const VERIFIED = TileStatus::CompletedVerified->value;

    public const UNVERIFIED = TileStatus::CompletedUnverified->value;

    public const TOLERANCE_GAP = TileStatus::CompletedWithToleranceGap->value;

    public const COUNT_EXCESS = TileStatus::CompletedWithCountExcess->value;

    /** Paged to the end; shortfall beyond the tolerance, below the split threshold: gap recorded, not complete (--refresh-gaps). */
    public const KNOWN_GAP = TileStatus::PartialWithKnownGap->value;

    /** Paged to the end at the smallest tile size, but a large shortfall. */
    public const PARTIAL = TileStatus::Partial->value;

    public const SPLIT = TileStatus::Split->value;

    public const FAILED = TileStatus::Failed->value;

    /** Legacy finished state (before 2026-11-08); reclassified by migration, never written now. */
    public const LEGACY_COMPLETED = TileStatus::LegacyCompleted->value;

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
            'gap_cells' => 'integer',
            'gap_percent' => 'float',
            'gap_recorded_at' => 'immutable_datetime',
            'excess_cells' => 'integer',
            'excess_percent' => 'float',
            'last_fetched_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function statusEnum(): TileStatus
    {
        return TileStatus::from($this->status);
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
