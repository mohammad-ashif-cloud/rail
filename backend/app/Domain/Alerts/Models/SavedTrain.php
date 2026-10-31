<?php

namespace App\Domain\Alerts\Models;

use App\Domain\Trains\Models\Train;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavedTrain extends Model
{
    protected $fillable = ['user_id', 'train_id', 'label'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function train(): BelongsTo
    {
        return $this->belongsTo(Train::class);
    }
}
