<?php

namespace App\Domain\Alerts\Models;

use App\Domain\Railway\Enums\AlertType;
use App\Domain\Stations\Models\Station;
use App\Domain\Trains\Models\Train;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    protected $fillable = ['user_id', 'train_id', 'station_id', 'alert_type', 'threshold_minutes', 'is_active', 'last_triggered_at'];

    protected function casts(): array
    {
        return [
            'alert_type' => AlertType::class,
            'threshold_minutes' => 'integer',
            'is_active' => 'boolean',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function train(): BelongsTo
    {
        return $this->belongsTo(Train::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
