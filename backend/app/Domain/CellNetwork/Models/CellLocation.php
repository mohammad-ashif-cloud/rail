<?php

namespace App\Domain\CellNetwork\Models;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Enums\RadioType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** An estimated cell position from an imported export. Static: never evidence of a live connection. */
class CellLocation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'radio_type' => RadioType::class,
            'quality' => CellQuality::class,
            'acquisition_method' => AcquisitionMethod::class,
            'coordinate_decimals' => 'integer',
            'source_retrieved_at' => 'immutable_datetime',
            'source_metadata' => 'array',
            'mcc' => 'integer',
            'mnc' => 'integer',
            'area_code' => 'integer',
            'cell_id' => 'integer',
            'unit' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'estimated_range_m' => 'integer',
            'sample_count' => 'integer',
            'changeable' => 'integer',
            'average_signal' => 'integer',
            'source_created_at' => 'immutable_datetime',
            'source_updated_at' => 'immutable_datetime',
            'imported_at' => 'immutable_datetime',
        ];
    }

    /** Bounding-box prefilter that can use the (latitude, longitude) index. */
    public function scopeWithinBox(Builder $query, float $minLat, float $minLng, float $maxLat, float $maxLng): void
    {
        $query->whereBetween('latitude', [$minLat, $maxLat])->whereBetween('longitude', [$minLng, $maxLng]);
    }
}
