<?php

namespace App\Domain\CellNetwork\Services;

use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\Region;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Data-quality and freshness figures for one region (docs/opencellid-data-quality.md). Everything is counted from
 * stored records and import logs; nothing is estimated. `source_updated_at` is when the source last saw a cell, not
 * proof it is on air today.
 */
class CellDataQualityService
{
    public function __construct(private readonly OperatorDirectory $operators) {}

    /** @return array<string, mixed> */
    public function statistics(Region $region): array
    {
        $total = $this->base($region)->count();
        $lastFull = $this->lastImport($region, CellDatasetImport::FULL);
        $last = $this->lastImport($region);

        return [
            'region' => $region->toArray(),
            'total_cells' => $total,
            'by_radio' => $this->technologies($region),
            'by_quality' => $this->countBy($region, 'quality'),
            'by_acquisition' => $this->countBy($region, 'acquisition_method'),
            'by_coordinate_precision' => $this->countBy($region, 'coordinate_precision'),
            'newest_retrieval' => ($r = $this->base($region)->max('source_retrieved_at')) ? CarbonImmutable::parse($r, 'UTC')->toIso8601ZuluString() : null,
            'by_sample_count' => $this->buckets($region, 'sample_count', [[null, 1, '1'], [2, 4, '2-4'], [5, 9, '5-9'], [10, 49, '10-49'], [50, null, '50+']]),
            'by_estimated_range_m' => $this->buckets($region, 'estimated_range_m', [[null, 500, '0-500'], [501, 1000, '501-1000'], [1001, 3000, '1001-3000'], [3001, 10000, '3001-10000'], [10001, null, '10000+']]),
            'operators' => count($this->operators($region)),
            'freshness' => $this->freshness($region),
            'outside_region' => $this->outsideRegion($region),
            'not_in_latest_full_export' => $lastFull ? $this->base($region)->where(fn ($q) => $q->whereNull('last_import_id')->orWhere('last_import_id', '<', $lastFull->id))->count() : null,
            'last_import' => $last ? $this->importSummary($last) : null,
            'last_full_import' => $lastFull ? $this->importSummary($lastFull) : null,
        ];
    }

    /** @return list<array{radio_type: string, count: int}> */
    public function technologies(Region $region): array
    {
        return collect($this->countBy($region, 'radio_type'))->map(fn ($n, $radio) => ['radio_type' => $radio, 'count' => $n])->values()->all();
    }

    /** @return list<array{mcc: int, mnc: int, operator: ?array, count: int}> */
    public function operators(Region $region): array
    {
        return $this->base($region)
            ->select('mcc', 'mnc', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('mcc', 'mnc')->orderBy('mcc')->orderBy('mnc')
            ->toBase()->get()
            ->map(fn ($r) => ['mcc' => (int) $r->mcc, 'mnc' => (int) $r->mnc, 'operator' => $this->operators->lookup((int) $r->mcc, (int) $r->mnc), 'count' => (int) $r->aggregate])
            ->all();
    }

    /**
     * Stored cells per grid square of the region's box. Empty squares are coverage gaps in the dataset, not
     * necessarily places without mobile service.
     *
     * @return array<string, mixed>
     */
    public function coverage(Region $region): array
    {
        $step = (float) config('opencellid.api_limits.coverage_grid_degrees');
        $b = $region->bbox;
        $rows = (int) ceil(round(($b['max_lat'] - $b['min_lat']) / $step, 6));
        $cols = (int) ceil(round(($b['max_lng'] - $b['min_lng']) / $step, 6));
        // Non-negative inside the box, so truncation is floor; MySQL's CAST rounds, hence FLOOR there.
        $floor = DB::connection()->getDriverName() === 'sqlite' ? 'CAST((%s) AS INTEGER)' : 'FLOOR(%s)';
        $rowExpr = sprintf($floor, '(latitude - ?) / ?');
        $colExpr = sprintf($floor, '(longitude - ?) / ?');

        $counts = $this->base($region)
            ->withinBox($b['min_lat'], $b['min_lng'], $b['max_lat'], $b['max_lng'])
            ->selectRaw("{$rowExpr} as grid_row, {$colExpr} as grid_col, COUNT(*) as aggregate", [$b['min_lat'], $step, $b['min_lng'], $step])
            ->groupBy('grid_row', 'grid_col')
            ->toBase()->get();

        $squares = [];
        foreach ($counts as $c) {
            // A point exactly on the max edge belongs to the last square.
            $row = min((int) $c->grid_row, $rows - 1);
            $col = min((int) $c->grid_col, $cols - 1);
            $key = "{$row}:{$col}";
            $squares[$key] = ($squares[$key] ?? 0) + (int) $c->aggregate;
        }
        $grid = [];
        foreach ($squares as $key => $count) {
            [$row, $col] = array_map('intval', explode(':', $key));
            $grid[] = [
                'row' => $row,
                'col' => $col,
                'min_lat' => round($b['min_lat'] + $row * $step, 6),
                'min_lng' => round($b['min_lng'] + $col * $step, 6),
                'count' => $count,
            ];
        }
        usort($grid, fn ($a, $z) => [$a['row'], $a['col']] <=> [$z['row'], $z['col']]);

        return [
            'region' => $region->toArray(),
            'grid_degrees' => $step,
            'rows' => $rows,
            'cols' => $cols,
            'squares_total' => $rows * $cols,
            'squares_with_cells' => count($grid),
            'squares_without_cells' => $rows * $cols - count($grid),
            'coverage_percent' => $rows * $cols === 0 ? 0.0 : round(count($grid) / ($rows * $cols) * 100, 1),
            'squares' => $grid,
            'note' => 'An empty square means the dataset has no cell located there, not that there is no mobile service.',
        ];
    }

    private function base(Region $region): Builder
    {
        return CellLocation::query()->where('source', config('opencellid.source'))->where('region_code', $region->code);
    }

    /** @return array<string, int> */
    private function countBy(Region $region, string $column): array
    {
        return $this->base($region)
            ->select($column, DB::raw('COUNT(*) as aggregate'))
            ->groupBy($column)->orderByDesc('aggregate')->orderBy($column)
            ->toBase()->pluck('aggregate', $column)->map(fn ($n) => (int) $n)->all();
    }

    /** @param  list<array{0: ?int, 1: ?int, 2: string}>  $ranges */
    private function buckets(Region $region, string $column, array $ranges): array
    {
        $cases = [];
        $bindings = [];
        foreach ($ranges as [$min, $max, $label]) {
            $cond = [];
            if ($min !== null) {
                $cond[] = "{$column} >= ?";
                $bindings[] = $min;
            }
            if ($max !== null) {
                $cond[] = "{$column} <= ?";
                $bindings[] = $max;
            }
            $cases[] = 'WHEN '.implode(' AND ', $cond).' THEN ?';
            $bindings[] = $label;
        }
        $expr = "CASE WHEN {$column} IS NULL THEN 'unknown' ".implode(' ', $cases).' END';
        $rows = $this->base($region)->selectRaw("{$expr} as bucket, COUNT(*) as aggregate", $bindings)->groupBy('bucket')->toBase()->pluck('aggregate', 'bucket');

        $out = [];
        foreach ([...array_column($ranges, 2), 'unknown'] as $label) {
            $out[$label] = (int) ($rows[$label] ?? 0);
        }

        return $out;
    }

    private function freshness(Region $region): array
    {
        $now = CarbonImmutable::now();
        $agg = $this->base($region)->selectRaw('MIN(source_updated_at) as oldest, MAX(source_updated_at) as newest')->toBase()->first();
        $count = fn (?CarbonImmutable $after, ?CarbonImmutable $before) => $this->base($region)
            ->when($after, fn ($q) => $q->where('source_updated_at', '>=', $after))
            ->when($before, fn ($q) => $q->where('source_updated_at', '<', $before))
            ->whereNotNull('source_updated_at')->count();

        return [
            'oldest_source_update' => $agg?->oldest ? CarbonImmutable::parse($agg->oldest, 'UTC')->toIso8601ZuluString() : null,
            'newest_source_update' => $agg?->newest ? CarbonImmutable::parse($agg->newest, 'UTC')->toIso8601ZuluString() : null,
            'updated_within' => [
                '6_months' => $count($now->subMonths(6), null),
                '6_to_12_months' => $count($now->subMonths(12), $now->subMonths(6)),
                '12_to_18_months' => $count($now->subMonths(18), $now->subMonths(12)),
                'older_than_18_months' => $count(null, $now->subMonths(18)),
                'unknown' => $this->base($region)->whereNull('source_updated_at')->count(),
            ],
            'note' => 'When the source last saw each cell. Exports only contain cells seen in the last 18 months; a date does not prove the cell is on air today.',
        ];
    }

    /** Stored records whose position is outside the region's current boundary (e.g. after narrowing it). */
    private function outsideRegion(Region $region): int
    {
        $b = $region->bbox;
        $outsideBox = $this->base($region)->where(fn ($q) => $q
            ->where('latitude', '<', $b['min_lat'])->orWhere('latitude', '>', $b['max_lat'])
            ->orWhere('longitude', '<', $b['min_lng'])->orWhere('longitude', '>', $b['max_lng']))->count();
        if ($region->polygon === null) {
            return $outsideBox;
        }
        $outsidePolygon = 0;
        foreach ($this->base($region)->withinBox($b['min_lat'], $b['min_lng'], $b['max_lat'], $b['max_lng'])->select('id', 'latitude', 'longitude')->lazyById(5000) as $c) {
            $outsidePolygon += $region->contains($c->latitude, $c->longitude) ? 0 : 1;
        }

        return $outsideBox + $outsidePolygon;
    }

    private function lastImport(Region $region, ?string $mode = null): ?CellDatasetImport
    {
        return CellDatasetImport::query()
            ->where(['source' => config('opencellid.source'), 'region_code' => $region->code, 'status' => CellDatasetImport::COMPLETED])
            ->when($mode, fn ($q) => $q->where('mode', $mode))
            ->latest('completed_at')->latest('id')->first();
    }

    /** @return array<string, mixed> */
    public function importSummary(CellDatasetImport $i): array
    {
        $inRegion = $i->inserted_rows + $i->updated_rows + $i->unchanged_rows + $i->duplicate_rows;

        return [
            'id' => $i->id,
            'mode' => $i->mode,
            'status' => $i->status,
            'snapshot_date' => $i->snapshot_date?->toDateString(),
            'completed_at' => $i->completed_at?->toIso8601ZuluString(),
            ...collect(CellDatasetImport::COUNTERS)->mapWithKeys(fn ($c) => [$c => $i->{$c}])->all(),
            'rejection_counts' => $i->rejection_counts ?? (object) [],
            // Shares of all rows read from the file.
            'valid_row_percent' => $i->processed_rows > 0 ? round(($i->processed_rows - $i->rejected_rows) / $i->processed_rows * 100, 2) : null,
            'valid_coordinate_percent' => $i->processed_rows > 0
                ? round(($i->processed_rows - ($i->rejection_counts['invalid_coordinates'] ?? 0)) / $i->processed_rows * 100, 2) : null,
            'duplicate_percent' => $inRegion > 0 ? round($i->duplicate_rows / $inRegion * 100, 2) : null,
        ];
    }
}
