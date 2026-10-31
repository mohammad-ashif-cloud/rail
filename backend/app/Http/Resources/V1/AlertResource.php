<?php

namespace App\Http\Resources\V1;

use App\Domain\Alerts\Models\Alert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Alert */
class AlertResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'train' => ['train_number' => $this->train->train_number, 'name' => $this->train->name],
            'station' => $this->station ? ['code' => $this->station->code, 'name' => $this->station->name] : null,
            'alert_type' => $this->alert_type->value,
            'threshold_minutes' => $this->threshold_minutes,
            'is_active' => $this->is_active,
            'last_triggered_at' => $this->last_triggered_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
