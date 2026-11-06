<?php

namespace App\Http\Requests\Api\V1;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Enums\RadioType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters shared by the cell-location endpoints. `radio` and `quality` accept comma-separated lists
 * (radio=LTE,NR), normalised to arrays before validation.
 */
abstract class CellFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['radio', 'quality', 'acquisition'] as $list) {
            $value = $this->input($list);
            if (is_string($value)) {
                $items = array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
                $this->merge([$list => $list === 'radio' ? array_map('strtoupper', $items) : array_map('strtolower', $items)]);
            }
        }
    }

    /** @return array<string, mixed> */
    protected function filterRules(): array
    {
        return [
            'region' => ['nullable', 'string', Rule::in(array_keys(config('opencellid.regions')))],
            'radio' => ['nullable', 'array', 'max:6'],
            'radio.*' => ['string', Rule::enum(RadioType::class)],
            'quality' => ['nullable', 'array', 'max:4'],
            'quality.*' => ['string', Rule::enum(CellQuality::class)],
            // export, area_api, cell_api
            'acquisition' => ['nullable', 'array', 'max:3'],
            'acquisition.*' => ['string', Rule::enum(AcquisitionMethod::class)],
            'mcc' => ['nullable', 'integer', 'between:200,799'],
            'mnc' => ['nullable', 'integer', 'between:0,32767'],
            'min_samples' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'max_range_m' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
