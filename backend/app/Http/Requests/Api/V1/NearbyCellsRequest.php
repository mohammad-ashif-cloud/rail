<?php

namespace App\Http\Requests\Api\V1;

class NearbyCellsRequest extends CellFilterRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->filterRules(),
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.01', 'max:'.(float) config('opencellid.api_limits.max_nearby_radius_km')],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('opencellid.api_limits.max_nearby_results')],
        ];
    }
}
