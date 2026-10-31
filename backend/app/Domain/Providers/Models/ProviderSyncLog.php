<?php

namespace App\Domain\Providers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderSyncLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['provider_id', 'endpoint', 'success', 'response_code', 'duration_ms', 'error_message'];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'response_code' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(RailwayProvider::class, 'provider_id');
    }
}
