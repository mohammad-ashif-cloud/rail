<?php

namespace App\Domain\Tracking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An actual arrival/departure the provider reported at one station of one journey (never a forecast).
 */
class TrainStationEvent extends Model
{
    protected $fillable = [
        'journey_id', 'provider_id', 'station_code', 'sequence', 'actual_arrival', 'actual_departure',
        'arrival_delay_minutes', 'departure_delay_minutes', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'actual_arrival' => 'immutable_datetime',
            'actual_departure' => 'immutable_datetime',
            'arrival_delay_minutes' => 'integer',
            'departure_delay_minutes' => 'integer',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(TrainJourney::class, 'journey_id');
    }
}
