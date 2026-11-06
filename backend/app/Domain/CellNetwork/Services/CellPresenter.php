<?php

namespace App\Domain\CellNetwork\Services;

use App\Domain\CellNetwork\Models\CellLocation;

/** API shape of a stored cell location, plus the attribution every cell response must carry. */
class CellPresenter
{
    public const NOTICE = 'Estimated cell locations from a community-maintained database. A cell location is not necessarily '
        .'a mast position, the range is an estimate rather than guaranteed coverage, and nothing here shows which cell a '
        .'train or phone is connected to.';

    public function __construct(private readonly OperatorDirectory $operators) {}

    /** @return array<string, mixed> */
    public function cell(CellLocation $c, ?float $distanceKm = null): array
    {
        return [
            'id' => $c->id,
            'radio_type' => $c->radio_type->value,
            'mcc' => $c->mcc,
            'mnc' => $c->mnc,
            'operator' => $this->operators->lookup($c->mcc, $c->mnc),
            'area_code' => $c->area_code,
            'area_code_type' => $c->radio_type->areaLabel(),
            'cell_id' => $c->cell_id,
            'unit' => $c->unit,
            'unit_type' => $c->unit === null ? null : $c->radio_type->unitLabel(),
            'latitude' => $c->latitude,
            'longitude' => $c->longitude,
            'location_basis' => 'estimated',
            'acquisition_method' => $c->acquisition_method->value,
            // How finely the coordinates were given, separate from the radio range below.
            'coordinate_precision' => $c->coordinate_precision,
            'coordinate_decimals' => $c->coordinate_decimals,
            'coordinate_uncertainty_m' => $c->coordinate_decimals === null ? null : (int) round(0.5 * 10 ** -$c->coordinate_decimals * 111_320),
            'precision_note' => $c->coordinate_precision === 'coarse_api_estimate'
                ? 'Coordinates rounded to 2 decimal places by the source (about 1 km grid). Approximate area, not a tower site.'
                : null,
            'estimated_range_m' => $c->estimated_range_m,
            'sample_count' => $c->sample_count,
            'quality' => $c->quality->value,
            'source' => $c->source,
            'region_code' => $c->region_code,
            'source_created_at' => $c->source_created_at?->toIso8601ZuluString(),
            'source_updated_at' => $c->source_updated_at?->toIso8601ZuluString(),
            'source_retrieved_at' => $c->source_retrieved_at?->toIso8601ZuluString(),
            ...($distanceKm === null ? [] : ['distance_km' => round($distanceKm, 3)]),
        ];
    }

    /** @return array<string, mixed> */
    public function meta(array $extra = []): array
    {
        return [
            'source' => config('opencellid.source'),
            ...$extra,
            'generated_at' => now()->toIso8601ZuluString(),
            'notice' => self::NOTICE,
            'attribution' => config('opencellid.attribution'),
        ];
    }
}
