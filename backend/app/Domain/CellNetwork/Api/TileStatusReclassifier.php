<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use Illuminate\Support\Facades\DB;

/**
 * Splits the legacy `completed` tile status into the states of TileStatus, from data already stored (no request):
 *
 * - no expected_count (finished on a short first page)  → completed_unverified
 * - unique_cells = expected_count                        → completed_verified
 * - unique_cells > expected_count                        → completed_with_count_excess (excess recorded)
 * - unique_cells < expected_count (within the tolerance) → completed_with_tolerance_gap (gap recorded)
 *
 * Only tiles still marked `completed` are touched, so a second run changes nothing. One audit row per tile; cells,
 * offsets, counts and parent/child links are left as they are.
 *
 * @return array<string, int> new status => tiles reclassified
 */
class TileStatusReclassifier
{
    public function reclassify(): array
    {
        $counts = [];
        CellApiTile::query()->where('status', CellApiTile::LEGACY_COMPLETED)->orderBy('id')->chunkById(500, function ($tiles) use (&$counts) {
            DB::transaction(function () use ($tiles, &$counts) {
                foreach ($tiles as $tile) {
                    [$status, $fields, $reason] = $this->classify($tile);
                    CellDataCorrection::log('cell_api_tiles', $tile->id, 'status', CellApiTile::LEGACY_COMPLETED, $status, $reason);
                    $tile->update(['status' => $status, ...$fields]);
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                }
            });
        });
        ksort($counts);

        return $counts;
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string} */
    private function classify(CellApiTile $tile): array
    {
        $expected = $tile->expected_count;
        $unique = $tile->unique_cells;
        $at = $tile->last_fetched_at ?? $tile->completed_at;

        if ($expected === null) {
            return [CellApiTile::UNVERIFIED, [], "Finished on a short first page ({$unique} cells); no getInAreaSize count was requested, so not independently verified."];
        }
        if ($unique === $expected) {
            return [CellApiTile::VERIFIED, [], "Counted {$expected}; {$unique} unique cells stored: exact match."];
        }
        if ($unique > $expected) {
            $excess = $unique - $expected;
            $percent = $expected > 0 ? round($excess / $expected * 100, 2) : 100.0;

            return [CellApiTile::COUNT_EXCESS, ['excess_cells' => $excess, 'excess_percent' => min($percent, 999.99), 'gap_recorded_at' => $at],
                "Counted {$expected}; {$unique} unique cells stored ({$excess} more than counted)."];
        }
        $gap = $expected - $unique;
        $percent = round($gap / $expected * 100, 2);

        return [CellApiTile::TOLERANCE_GAP, ['gap_cells' => $gap, 'gap_percent' => $percent, 'gap_recorded_at' => $at,
            'last_error' => "Within tolerance: counted {$expected}, received {$unique} unique cells ({$percent}% short). Not an exact match."],
            "Counted {$expected}; {$unique} unique cells stored ({$gap} short, {$percent}%), accepted within the tolerance."];
    }
}
