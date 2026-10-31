<?php

namespace App\Domain\Stations\Models;

use App\Domain\Routes\Models\TrainRoute;
use Database\Factories\StationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(StationFactory::class)]
class Station extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'latitude', 'longitude', 'city', 'state', 'railway_zone', 'address', 'data_source',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TrainRoute::class);
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function scopeWithCoordinates(Builder $query): Builder
    {
        return $query->whereNotNull('latitude')->whereNotNull('longitude');
    }
}
