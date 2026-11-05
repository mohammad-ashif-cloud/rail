<?php

namespace App\Domain\Crowd\Models;

use App\Domain\Tracking\Models\TrainJourney;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One GPS point a passenger shared for a journey. Raw data: deleted after an hour, never shown individually. */
class CrowdSample extends Model
{
    public $timestamps = false;

    protected $fillable = ['journey_id', 'contributor', 'latitude', 'longitude', 'accuracy_m', 'speed_kmh', 'along_km', 'recorded_at', 'received_at'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'integer',
            'speed_kmh' => 'integer',
            'along_km' => 'float',
            'recorded_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(TrainJourney::class, 'journey_id');
    }
}
