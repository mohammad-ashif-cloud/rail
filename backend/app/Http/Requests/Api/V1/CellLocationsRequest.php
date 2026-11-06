<?php

namespace App\Http\Requests\Api\V1;

/**
 * Cell locations in a map viewport (`bbox=minLng,minLat,maxLng,maxLat`), by identifier, or along a train's route
 * (`train` + `corridor_km`). Always bounded by `limit`.
 */
class CellLocationsRequest extends CellFilterRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_string($this->input('bbox'))) {
            $parts = explode(',', $this->input('bbox'));
            $this->merge(['bbox' => count($parts) === 4 && array_filter($parts, 'is_numeric') === $parts ? array_map('floatval', $parts) : 'invalid']);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->filterRules(),
            'bbox' => ['nullable', 'array', 'size:4'],
            'bbox.0' => ['required_with:bbox', 'numeric', 'between:-180,180'],
            'bbox.1' => ['required_with:bbox', 'numeric', 'between:-90,90'],
            'bbox.2' => ['required_with:bbox', 'numeric', 'between:-180,180', 'gte:bbox.0'],
            'bbox.3' => ['required_with:bbox', 'numeric', 'between:-90,90', 'gte:bbox.1'],
            'area_code' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'cell_id' => ['nullable', 'integer', 'min:0', 'max:68719476735'],
            'train' => ['nullable', 'string', 'regex:/^[0-9A-Za-z]{4,6}$/'],
            'corridor_km' => ['nullable', 'required_with:train', 'numeric', 'min:0.1', 'max:'.(float) config('opencellid.api_limits.max_corridor_km')],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('opencellid.api_limits.max_index_results')],
        ];
    }

    public function messages(): array
    {
        return ['bbox.array' => 'bbox must be minLng,minLat,maxLng,maxLat.', 'bbox.size' => 'bbox must be minLng,minLat,maxLng,maxLat.'];
    }
}
