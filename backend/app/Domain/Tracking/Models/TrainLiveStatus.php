<?php

namespace App\Domain\Tracking\Models;

use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Stations\Models\Station;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainLiveStatus extends Model
{
    protected $table = 'train_live_status';

    protected $fillable = [
        'journey_id', 'provider_id', 'latitude', 'longitude', 'speed_kmh', 'delay_minutes', 'location_type',
        'last_station_id', 'last_station_reported', 'next_station_id', 'next_scheduled_arrival', 'status_text', 'last_reported_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'speed_kmh' => 'integer',
            'delay_minutes' => 'integer',
            'location_type' => LocationType::class,
            'last_station_reported' => 'boolean',
            'next_scheduled_arrival' => 'immutable_datetime',
            'last_reported_at' => 'datetime',
        ];
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(TrainJourney::class, 'journey_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(RailwayProvider::class, 'provider_id');
    }

    public function lastStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'last_station_id');
    }

    public function nextStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'next_station_id');
    }
}
