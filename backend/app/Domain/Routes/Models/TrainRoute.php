<?php

namespace App\Domain\Routes\Models;

use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use Database\Factories\TrainRouteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One timetable point of a train. Times are Asia/Kolkata local timetable times.
 *
 * The open dataset includes pass-through timing points (halt_minutes = 0) as well as halts.
 * Pass-through points improve route geometry and position interpolation; passenger-facing
 * lists (boards, "stops between") use only halts — see scopeHalting().
 */
#[UseFactory(TrainRouteFactory::class)]
class TrainRoute extends Model
{
    use HasFactory;

    protected $fillable = [
        'train_id', 'station_id', 'sequence', 'day_offset', 'arrival_time', 'departure_time', 'halt_minutes', 'distance_km',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'day_offset' => 'integer',
            'halt_minutes' => 'integer',
            'distance_km' => 'float',
        ];
    }

    /** Origin, destination, or a stop with a scheduled halt. */
    public function isHalt(): bool
    {
        return $this->arrival_time === null || $this->departure_time === null || (int) $this->halt_minutes > 0;
    }

    public function scopeHalting(Builder $query, string $table = 'train_routes'): Builder
    {
        return $query->where(fn ($q) => $q->where("$table.halt_minutes", '>', 0)
            ->orWhereNull("$table.arrival_time")
            ->orWhereNull("$table.departure_time"));
    }

    public function train(): BelongsTo
    {
        return $this->belongsTo(Train::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
