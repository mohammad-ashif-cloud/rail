<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Regions\Region;
use InvalidArgumentException;

/**
 * Splits a region into boxes small enough for cell/getInArea. A degree box shrinks in width towards the poles, so
 * every row is sized from its own latitudes and every box is checked with OpenCellIdClient::boxAreaM2 (an
 * over-estimate) against max_bbox_m2 × area_safety_factor.
 */
class TileGrid
{
    private const KM_PER_DEG_LAT_MIN = 110.574;

    public function limitM2(): float
    {
        return (float) config('opencellid.api.max_bbox_m2') * (float) config('opencellid.area_fetch.area_safety_factor');
    }

    /**
     * @return list<array{key: string, min_lat: float, min_lng: float, max_lat: float, max_lng: float, area_m2: int}>
     */
    public function plan(Region $region, float $tileKm, ?RailCorridor $corridor = null): array
    {
        if ($tileKm <= 0 || $tileKm > 2.0) {
            throw new InvalidArgumentException('Tile size must be more than 0 and at most 2 km (the API limit is 4 km²).');
        }
        $b = $region->bbox;
        // Equal-height rows, never taller than the requested side.
        $rows = (int) ceil(($b['max_lat'] - $b['min_lat']) * self::KM_PER_DEG_LAT_MIN / $tileKm);
        $dLat = ($b['max_lat'] - $b['min_lat']) / $rows;

        $tiles = [];
        for ($r = 0; $r < $rows; $r++) {
            $minLat = $b['min_lat'] + $r * $dLat;
            $maxLat = $r === $rows - 1 ? $b['max_lat'] : $minLat + $dLat;
            // Widest at the row's equatorward edge: size the columns there, then cap by the area formula.
            $kmPerDegLng = 111.32 * cos(deg2rad(min(abs($minLat), abs($maxLat))));
            $dLngSide = $tileKm / $kmPerDegLng;
            $r2 = 6_378_137.0 ** 2;
            // 0.999: margin for rounding the corners to 6 decimals.
            $dLngArea = 0.999 * rad2deg($this->limitM2() / ($r2 * abs(sin(deg2rad($maxLat)) - sin(deg2rad($minLat)))));
            $cols = (int) ceil(($b['max_lng'] - $b['min_lng']) / min($dLngSide, $dLngArea));
            $dLng = ($b['max_lng'] - $b['min_lng']) / $cols;

            for ($c = 0; $c < $cols; $c++) {
                $box = [
                    'min_lat' => round($minLat, 6),
                    'min_lng' => round($b['min_lng'] + $c * $dLng, 6),
                    'max_lat' => round($maxLat, 6),
                    'max_lng' => round($c === $cols - 1 ? $b['max_lng'] : $b['min_lng'] + ($c + 1) * $dLng, 6),
                ];
                if (! $this->keep($box, $region, $corridor)) {
                    continue;
                }
                $tiles[] = ['key' => "r{$r}c{$c}", ...$box, 'area_m2' => $this->checkedArea($box)];
            }
        }

        return $tiles;
    }

    /**
     * Creates the grid's root tiles that do not exist yet. Existing tiles keep their status (resume).
     *
     * @return int tiles created
     */
    public function ensure(Region $region, string $gridHash, array $plan): int
    {
        $existing = CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash])->whereNull('parent_id')
            ->pluck('tile_key')->flip();
        $now = now();
        $new = array_values(array_filter($plan, fn ($t) => ! isset($existing[$t['key']])));
        foreach (array_chunk($new, 500) as $chunk) {
            CellApiTile::query()->insert(array_map(fn ($t) => [
                'region_code' => $region->code, 'grid_hash' => $gridHash, 'tile_key' => $t['key'], 'depth' => 0,
                'min_lat' => $t['min_lat'], 'min_lng' => $t['min_lng'], 'max_lat' => $t['max_lat'], 'max_lng' => $t['max_lng'],
                'area_m2' => $t['area_m2'], 'status' => CellApiTile::PENDING, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        return count($new);
    }

    public function canSplit(CellApiTile $tile): bool
    {
        $heightKm = ($tile->max_lat - $tile->min_lat) * self::KM_PER_DEG_LAT_MIN;

        return $heightKm / 2 >= (float) config('opencellid.area_fetch.min_tile_km');
    }

    /** Replaces a tile by its four quadrants (those still inside the region/corridor). @return int children created */
    public function split(CellApiTile $tile, Region $region, ?RailCorridor $corridor): int
    {
        $midLat = round(($tile->min_lat + $tile->max_lat) / 2, 6);
        $midLng = round(($tile->min_lng + $tile->max_lng) / 2, 6);
        $quadrants = [
            ['min_lat' => $tile->min_lat, 'min_lng' => $tile->min_lng, 'max_lat' => $midLat, 'max_lng' => $midLng],
            ['min_lat' => $tile->min_lat, 'min_lng' => $midLng, 'max_lat' => $midLat, 'max_lng' => $tile->max_lng],
            ['min_lat' => $midLat, 'min_lng' => $tile->min_lng, 'max_lat' => $tile->max_lat, 'max_lng' => $midLng],
            ['min_lat' => $midLat, 'min_lng' => $midLng, 'max_lat' => $tile->max_lat, 'max_lng' => $tile->max_lng],
        ];
        $created = 0;
        foreach ($quadrants as $q => $box) {
            if (! $this->keep($box, $region, $corridor)) {
                continue;
            }
            CellApiTile::query()->firstOrCreate(
                ['region_code' => $tile->region_code, 'grid_hash' => $tile->grid_hash, 'tile_key' => "{$tile->tile_key}/{$q}"],
                [...$box, 'parent_id' => $tile->id, 'depth' => $tile->depth + 1, 'area_m2' => $this->checkedArea($box), 'status' => CellApiTile::PENDING],
            );
            $created++;
        }

        return $created;
    }

    private function keep(array $box, Region $region, ?RailCorridor $corridor): bool
    {
        if ($corridor && ! $corridor->touches($box)) {
            return false;
        }
        if ($region->polygon === null) {
            return true;
        }
        // Any corner or the centre inside the polygon, or any polygon vertex inside the box.
        $points = [[$box['min_lat'], $box['min_lng']], [$box['min_lat'], $box['max_lng']], [$box['max_lat'], $box['min_lng']],
            [$box['max_lat'], $box['max_lng']], [($box['min_lat'] + $box['max_lat']) / 2, ($box['min_lng'] + $box['max_lng']) / 2]];
        foreach ($points as [$lat, $lng]) {
            if ($region->contains($lat, $lng)) {
                return true;
            }
        }
        foreach ($region->polygon as [$lng, $lat]) {
            if ($lat >= $box['min_lat'] && $lat <= $box['max_lat'] && $lng >= $box['min_lng'] && $lng <= $box['max_lng']) {
                return true;
            }
        }

        return false;
    }

    private function checkedArea(array $box): int
    {
        $area = OpenCellIdClient::boxAreaM2($box);
        if ($area > $this->limitM2()) {
            throw new InvalidArgumentException(sprintf('Tile area %.0f m² exceeds the limit %.0f m².', $area, $this->limitM2()));
        }

        return (int) ceil($area);
    }
}
