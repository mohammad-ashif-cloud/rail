<?php

namespace App\Domain\Trains\Models;

use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Models\TrainJourney;
use Database\Factories\TrainFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(TrainFactory::class)]
class Train extends Model
{
    use HasFactory;

    protected $fillable = [
        'train_number', 'name', 'train_type', 'railway_zone', 'source_station_id', 'destination_station_id',
        'distance_km', 'duration_minutes', 'departure_time', 'arrival_time', 'classes', 'return_train_number',
        'is_active', 'data_source',
    ];

    protected function casts(): array
    {
        return [
            'classes' => 'array',
            'is_active' => 'boolean',
            'distance_km' => 'integer',
            'duration_minutes' => 'integer',
        ];
    }

    public function sourceStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'source_station_id');
    }

    public function destinationStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'destination_station_id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TrainRoute::class)->orderBy('sequence');
    }

    public function journeys(): HasMany
    {
        return $this->hasMany(TrainJourney::class);
    }
}
