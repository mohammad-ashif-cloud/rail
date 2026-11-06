<?php

namespace App\Domain\CellNetwork\Regions;

/**
 * A configured import region (config('opencellid.regions')): a bounding box, optionally refined by a polygon.
 */
final class Region
{
    /**
     * @param  array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}  $bbox
     * @param  list<array{0: float, 1: float}>|null  $polygon  [lng, lat] ring
     * @param  list<string>  $places
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly array $bbox,
        public readonly ?array $polygon = null,
        public readonly array $places = [],
    ) {}

    public function contains(float $lat, float $lng): bool
    {
        $b = $this->bbox;
        if ($lat < $b['min_lat'] || $lat > $b['max_lat'] || $lng < $b['min_lng'] || $lng > $b['max_lng']) {
            return false;
        }

        return $this->polygon === null || self::inPolygon($this->polygon, $lng, $lat);
    }

    /** @return array{code: string, name: string, bbox: array, has_polygon: bool, places: list<string>, boundary_note: string} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'bbox' => $this->bbox,
            'has_polygon' => $this->polygon !== null,
            'places' => $this->places,
            'boundary_note' => 'Pilot extraction area, not an official administrative boundary.',
        ];
    }

    /** Ray casting; points exactly on an edge may fall either way, which is fine for a pilot boundary. */
    private static function inPolygon(array $ring, float $x, float $y): bool
    {
        $inside = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
