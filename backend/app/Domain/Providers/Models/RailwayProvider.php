<?php

namespace App\Domain\Providers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RailwayProvider extends Model
{
    protected $fillable = [
        'key', 'name', 'is_active', 'priority', 'capabilities', 'last_success_at', 'last_failure_at', 'failure_count',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'priority' => 'integer',
            'capabilities' => 'array',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'failure_count' => 'integer',
        ];
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(ProviderSyncLog::class, 'provider_id');
    }
}
