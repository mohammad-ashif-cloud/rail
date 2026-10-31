<?php

namespace App\Domain\Tracking\Models;

use App\Domain\Railway\Enums\LocationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainStatusHistory extends Model
{
    protected $table = 'train_status_history';

    public $timestamps = false;

    protected $fillable = [
        'journey_id', 'provider_id', 'station_id', 'latitude', 'longitude', 'location_type', 'status',
        'delay_minutes', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'delay_minutes' => 'integer',
            'location_type' => LocationType::class,
            'recorded_at' => 'datetime',
        ];
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(TrainJourney::class, 'journey_id');
    }
}
