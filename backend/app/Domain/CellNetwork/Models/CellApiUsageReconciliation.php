<?php

namespace App\Domain\CellNetwork\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Usage totals copied from the OpenCelliD dashboard for one day, next to the local figures at that moment. */
class CellApiUsageReconciliation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'usage_date' => 'immutable_date',
            'dashboard_requests' => 'integer',
            'dashboard_credits' => 'integer',
            'dashboard_endpoints' => 'array',
            'dashboard_daily_limit' => 'integer',
            'local_requests' => 'integer',
            'local_estimated_credits' => 'integer',
            'local_endpoints' => 'array',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    /** The latest entry for each day from `$from` on (a later entry for the same day supersedes earlier ones). */
    public static function latestPerDate(CarbonImmutable $from): Collection
    {
        return static::query()->where('usage_date', '>=', $from->toDateString())
            ->orderByDesc('recorded_at')->orderByDesc('id')->get()
            ->unique(fn (self $r) => $r->usage_date->toDateString())->values();
    }
}
