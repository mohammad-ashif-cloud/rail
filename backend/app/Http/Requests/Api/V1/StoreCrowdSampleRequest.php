<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/** One GPS fix a passenger chose to share (see docs/crowd-positions.md). */
class StoreCrowdSampleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            // Random per-journey token generated on the phone; only an HMAC of it is stored.
            'token' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'latitude' => ['required', 'numeric', 'between:6,38'],
            'longitude' => ['required', 'numeric', 'between:68,98'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:100000'],
            'speed' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'recorded_at' => ['required', 'integer', 'min:0'],
            'simulated' => ['sometimes', 'boolean'],
            // Mobile network cells the phone sees (Android app only): network identifiers, nothing about the phone.
            'cells' => ['sometimes', 'array', 'max:12'],
            'cells.*.radio' => ['required', 'string', 'in:gsm,wcdma,lte,nr'],
            'cells.*.mcc' => ['required', 'integer', 'between:100,999'],
            'cells.*.mnc' => ['required', 'integer', 'between:0,999'],
            'cells.*.area' => ['required', 'integer', 'between:0,16777215'],
            'cells.*.cid' => ['required', 'integer', 'between:0,68719476735'],
        ];
    }

    /** @return list<array{radio: string, mcc: int, mnc: int, area: int, cid: int}> */
    public function cells(): array
    {
        return array_map(fn (array $cell) => [
            'radio' => (string) $cell['radio'],
            'mcc' => (int) $cell['mcc'],
            'mnc' => (int) $cell['mnc'],
            'area' => (int) $cell['area'],
            'cid' => (int) $cell['cid'],
        ], array_values($this->validated('cells') ?? []));
    }
}
