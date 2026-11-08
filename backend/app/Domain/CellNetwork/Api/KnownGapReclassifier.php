<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use Illuminate\Support\Facades\DB;

/**
 * One-off data fix for tiles split under the old rule: a tile paged to the end whose unique cells fell short of the
 * count by any amount above the tolerance was split, and its quadrants would fetch the same cells again. Under the
 * new rule a gap below `known_gap_max_percent` is recorded instead (status partial_with_known_gap).
 *
 * Only tiles that match all of these are changed: status split, a "Counted X but received Y" reason (not a pre-split
 * for size), paged to the end (next_offset ≥ unique cells, no pre-split), gap below the threshold, and quadrants that
 * were never fetched (no credits, no rows). The never-fetched quadrants are deleted. Idempotent; audited.
 */
class KnownGapReclassifier
{
    /** @return list<int> tile ids reclassified */
    public function reclassify(): array
    {
        $max = (float) config('opencellid.area_fetch.known_gap_max_percent');
        $changed = [];
        $candidates = CellApiTile::query()->where('status', CellApiTile::SPLIT)
            ->where('last_error', 'like', 'Counted % but received % unique cells: split.')
            ->whereNotNull('expected_count')->where('expected_count', '>', 0)->get();

        foreach ($candidates as $tile) {
            $gap = $tile->expected_count - $tile->unique_cells;
            $percent = round($gap / $tile->expected_count * 100, 2);
            $children = CellApiTile::query()->where('parent_id', $tile->id);
            $untouched = (clone $children)->where(fn ($q) => $q->where('status', '!=', CellApiTile::PENDING)
                ->orWhere('credits_used', '>', 0)->orWhere('fetched_rows', '>', 0))->doesntExist();
            if ($gap <= 0 || $percent >= $max || $tile->next_offset < $tile->unique_cells || ! $untouched) {
                continue;
            }

            DB::transaction(function () use ($tile, $gap, $percent, $children) {
                $removed = (clone $children)->count();
                CellDataCorrection::log('cell_api_tiles', $tile->id, 'status', CellApiTile::SPLIT, CellApiTile::KNOWN_GAP,
                    "Split only for a {$percent}% count gap after full paging; recorded as a known gap instead. Removed {$removed} never-fetched quadrant tiles.");
                (clone $children)->delete();
                $tile->update([
                    'status' => CellApiTile::KNOWN_GAP,
                    'gap_cells' => $gap,
                    'gap_percent' => $percent,
                    'gap_recorded_at' => $tile->last_fetched_at,
                    'completed_at' => null,
                    'last_error' => "Known gap: counted {$tile->expected_count}, received {$tile->unique_cells} unique cells ({$percent}%). Not verified complete.",
                ]);
            });
            $changed[] = $tile->id;
        }

        return $changed;
    }
}
