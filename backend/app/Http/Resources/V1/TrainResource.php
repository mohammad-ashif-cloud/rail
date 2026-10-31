<?php

namespace App\Http\Resources\V1;

use App\Domain\Trains\Models\Train;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Train */
class TrainResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'train_number' => $this->train_number,
            'name' => $this->name,
            'train_type' => $this->train_type,
            'railway_zone' => $this->railway_zone,
            'source' => $this->stationRef($this->sourceStation),
            'destination' => $this->stationRef($this->destinationStation),
            'distance_km' => $this->distance_km,
            'duration_minutes' => $this->duration_minutes,
            'departure_time' => $this->hm($this->departure_time),
            'arrival_time' => $this->hm($this->arrival_time),
            'classes' => $this->classes ?? [],
            'return_train_number' => $this->return_train_number,
            'data_source' => $this->data_source,
            'stops' => TrainStopResource::collection($this->whenLoaded('stops')),
        ];
    }

    private function stationRef($station): ?array
    {
        return $station ? ['code' => $station->code, 'name' => $station->name] : null;
    }

    private function hm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }
}
