<?php

namespace App\Domain\CellNetwork\Services;

use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RouteCorridor;
use App\Domain\Railway\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Searches stored cell locations. Every geographic query starts with a latitude/longitude box the
 * (latitude, longitude) index can serve; exact distances are then computed in PHP. Results are always bounded.
 */
class CellLocationQuery
{
    private const KM_PER_DEG_LAT = 110.574;

    private const KM_PER_DEG_LNG = 111.32;

    /**
     * @param  array<string, mixed>  $f  validated filters (CellLocationsRequest)
     * @return array{cells: Collection<int, CellLocation>, truncated: bool}
     */
    public function search(array $f, ?RouteCorridor $corridor = null): array
    {
        $limit = (int) ($f['limit'] ?? config('opencellid.api_limits.max_index_results'));
        $query = $this->filtered($f);
        if (isset($f['bbox'])) {
            [$minLng, $minLat, $maxLng, $maxLat] = $f['bbox'];
            $query->withinBox($minLat, $minLng, $maxLat, $maxLng);
        }
        if ($corridor) {
            $b = $corridor->bbox();
            $query->withinBox($b['min_lat'], $b['min_lng'], $b['max_lat'], $b['max_lng']);
        }
        if ($corridor === null) {
            // Best-supported cells first, so a truncated viewport still shows the most reliable ones.
            $cells = $query->orderByRaw('sample_count IS NULL')->orderByDesc('sample_count')->orderBy('id')->limit($limit + 1)->get();

            return ['cells' => $cells->take($limit)->values(), 'truncated' => $cells->count() > $limit];
        }

        $cells = collect();
        foreach ($query->lazyById(1000) as $cell) {
            if ($corridor->contains($cell->latitude, $cell->longitude)) {
                $cells->push($cell);
                if ($cells->count() > $limit) {
                    break;
                }
            }
        }

        return ['cells' => $cells->take($limit)->values(), 'truncated' => $cells->count() > $limit];
    }

    /**
     * Nearest stored cells within `radius_km` of a point, closest first.
     *
     * @return Collection<int, array{cell: CellLocation, distance_km: float}>
     */
    public function nearby(float $lat, float $lng, float $radiusKm, array $f): Collection
    {
        $limit = (int) ($f['limit'] ?? 50);
        $dLat = $radiusKm / self::KM_PER_DEG_LAT;
        $kx = cos(deg2rad($lat));
        $dLng = $radiusKm / (self::KM_PER_DEG_LNG * max($kx, 0.01));

        // Order by an equirectangular distance (plain arithmetic, portable SQL) and fetch a margin; the exact
        // great-circle distance decides inclusion and order below.
        $candidates = $this->filtered($f)
            ->withinBox($lat - $dLat, $lng - $dLng, $lat + $dLat, $lng + $dLng)
            ->orderByRaw('((latitude - ?) * (latitude - ?)) + ((longitude - ?) * ?) * ((longitude - ?) * ?)', [$lat, $lat, $lng, $kx, $lng, $kx])
            ->orderBy('id')
            ->limit($limit * 2 + 10)
            ->get();

        return $candidates
            ->map(fn (CellLocation $c) => ['cell' => $c, 'distance_km' => Geo::distanceKm($lat, $lng, $c->latitude, $c->longitude)])
            ->filter(fn ($row) => $row['distance_km'] <= $radiusKm)
            ->sortBy([['distance_km', 'asc'], [fn ($a, $b) => $a['cell']->id <=> $b['cell']->id]])
            ->take($limit)
            ->values();
    }

    private function filtered(array $f): Builder
    {
        $query = CellLocation::query()->where('source', config('opencellid.source'));
        if (! empty($f['region'])) {
            $query->where('region_code', $f['region']);
        }
        if (! empty($f['radio'])) {
            $query->whereIn('radio_type', $f['radio']);
        }
        if (! empty($f['acquisition'])) {
            $query->whereIn('acquisition_method', $f['acquisition']);
        }
        if (! empty($f['quality'])) {
            $query->whereIn('quality', $f['quality']);
        }
        foreach (['mcc' => 'mcc', 'mnc' => 'mnc', 'area_code' => 'area_code', 'cell_id' => 'cell_id'] as $param => $column) {
            if (isset($f[$param])) {
                $query->where($column, (int) $f[$param]);
            }
        }
        if (isset($f['min_samples'])) {
            $query->where('sample_count', '>=', (int) $f['min_samples']);
        }
        if (isset($f['max_range_m'])) {
            $query->where('estimated_range_m', '<=', (int) $f['max_range_m']);
        }

        return $query;
    }
}
