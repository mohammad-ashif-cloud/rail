<?php

namespace App\Domain\Tracking\Models;

use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Trains\Models\Train;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrainJourney extends Model
{
    protected $fillable = ['train_id', 'journey_date', 'running_status', 'started_at', 'completed_at'];

    protected function casts(): array
    {
        return [
            'journey_date' => 'date:Y-m-d',
            'running_status' => RunningStatus::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function train(): BelongsTo
    {
        return $this->belongsTo(Train::class);
    }

    public function liveStatus(): HasOne
    {
        return $this->hasOne(TrainLiveStatus::class, 'journey_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(TrainStatusHistory::class, 'journey_id')->orderBy('recorded_at');
    }
}
