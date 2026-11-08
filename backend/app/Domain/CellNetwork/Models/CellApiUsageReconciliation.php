<?php

namespace App\Domain\CellNetwork\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Usage totals copied from the OpenCelliD dashboard for one day, next to the local figures at that moment. Entries are
 * never deleted or edited: a wrong entry is replaced by a correction entry (corrects_id + correction_reason) and keeps
 * `superseded_by`.
 */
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
            'corrects_id' => 'integer',
            'superseded_by' => 'integer',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    /** Entries not replaced by a correction. */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('superseded_by');
    }

    /** Dashboard credits beyond the local estimate when this entry was made (never negative). */
    public function excessCredits(): int
    {
        return max(0, $this->dashboard_credits - $this->local_estimated_credits);
    }

    /** The latest active entry for each day from `$from` on. */
    public static function latestPerDate(CarbonImmutable $from): Collection
    {
        return static::query()->active()->where('usage_date', '>=', $from->toDateString())
            ->orderByDesc('recorded_at')->orderByDesc('id')->get()
            ->unique(fn (self $r) => $r->usage_date->toDateString())->values();
    }

    /**
     * Usage the dashboard showed beyond the local log, per day from `$from` on: the LARGEST excess among the day's
     * active entries. Monotonic: a later snapshot taken before the dashboard caught up (lower than the local log) cannot
     * reduce an excess established earlier; only an explicit correction can.
     *
     * @return array<string, int> date => credits
     */
    public static function excessPerDate(CarbonImmutable $from): array
    {
        $out = [];
        foreach (static::query()->active()->where('usage_date', '>=', $from->toDateString())->get() as $r) {
            $date = $r->usage_date->toDateString();
            $out[$date] = max($out[$date] ?? 0, $r->excessCredits());
        }

        return $out;
    }
}
