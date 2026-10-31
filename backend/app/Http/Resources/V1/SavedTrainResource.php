<?php

namespace App\Http\Resources\V1;

use App\Domain\Alerts\Models\SavedTrain;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SavedTrain */
class SavedTrainResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'train' => new TrainResource($this->train),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
