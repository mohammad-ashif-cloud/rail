<?php

namespace App\Domain\Crowd\Models;

use Illuminate\Database\Eloquent\Model;

/** A mobile network cell and the area its signal is seen from on trains. Aggregated: no individual points. */
class CellTower extends Model
{
    public $timestamps = false;

    protected $fillable = ['radio', 'mcc', 'mnc', 'area', 'cid', 'samples', 'latitude_sum', 'longitude_sum',
        'min_latitude', 'max_latitude', 'min_longitude', 'max_longitude', 'last_seen_on'];

    protected function casts(): array
    {
        return [
            'mcc' => 'integer',
            'mnc' => 'integer',
            'area' => 'integer',
            'cid' => 'integer',
            'samples' => 'integer',
            'latitude_sum' => 'float',
            'longitude_sum' => 'float',
            'min_latitude' => 'float',
            'max_latitude' => 'float',
            'min_longitude' => 'float',
            'max_longitude' => 'float',
            'last_seen_on' => 'date',
        ];
    }

    /** @return array{latitude: float, longitude: float}|null Mean position it was seen from. */
    public function centre(): ?array
    {
        if ($this->samples === 0) {
            return null;
        }

        return ['latitude' => $this->latitude_sum / $this->samples, 'longitude' => $this->longitude_sum / $this->samples];
    }
}
