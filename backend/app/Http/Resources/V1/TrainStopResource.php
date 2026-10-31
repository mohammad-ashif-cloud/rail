<?php

namespace App\Http\Resources\V1;

use App\Domain\Routes\Models\TrainRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrainRoute */
class TrainStopResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $station = $this->station;

        return [
            'sequence' => $this->sequence,
            'station' => $station ? [
                'code' => $station->code,
                'name' => $station->name,
                'latitude' => $station->latitude,
                'longitude' => $station->longitude,
                'state' => $station->state,
            ] : null,
            'day' => $this->day_offset,
            'arrival_time' => $this->arrival_time ? substr($this->arrival_time, 0, 5) : null,
            'departure_time' => $this->departure_time ? substr($this->departure_time, 0, 5) : null,
            'halt_minutes' => $this->halt_minutes,
            'is_halt' => $this->isHalt(),
            'distance_km' => $this->distance_km,
        ];
    }
}
