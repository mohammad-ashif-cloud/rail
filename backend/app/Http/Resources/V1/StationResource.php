<?php

namespace App\Http\Resources\V1;

use App\Domain\Stations\Models\Station;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Station */
class StationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'city' => $this->city,
            'state' => $this->state,
            'railway_zone' => $this->railway_zone,
            'address' => $this->address,
            'has_coordinates' => $this->hasCoordinates(),
            'data_source' => $this->data_source,
            'trains_calling' => $this->whenCounted('stops'),
        ];
    }
}
