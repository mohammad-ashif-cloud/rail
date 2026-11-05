<?php

namespace App\Http\Requests\Api\V1;

class NearbyTrainsRequest extends JourneyDateRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('railverse.nearby.max_results')],
            'direction' => ['nullable', 'string', 'in:all,same,opposite'],
        ];
    }
}
