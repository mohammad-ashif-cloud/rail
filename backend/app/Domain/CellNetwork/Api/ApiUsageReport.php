<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use Carbon\CarbonImmutable;

/**
 * API usage for the admin report and `railverse:opencellid:status`. Keeps four kinds of numbers apart:
 * HTTP requests (known), estimated credits (per-endpoint model), provider-reported credits (none so far) and
 * dashboard-confirmed credits (entered by the owner). Remaining credit is always labelled an estimate.
 */
class ApiUsageReport
{
    public function __construct(private readonly CreditLedger $ledger, private readonly CreditReconciler $reconciler) {}

    /** @return array<string, mixed> */
    public function report(?string $regionCode = null): array
    {
        $now = CarbonImmutable::now();
        $today = $now->startOfDay();
        $lastReconciliation = CellApiUsageReconciliation::query()->latest('recorded_at')->latest('id')->first();
        $todayReconciliation = CellApiUsageReconciliation::latestPerDate($today)->first();
        $limitEntry = CellApiUsageReconciliation::query()->whereNotNull('dashboard_daily_limit')->latest('recorded_at')->first();
        $maxAge = (int) config('opencellid.api.limit_confirmation_max_age_days');
        $lastOk = CellApiRequest::query()->where('outcome', 'ok')->max('requested_at');

        $runs = CellDatasetImport::query()->where('mode', CellDatasetImport::API)
            ->when($regionCode, fn ($q) => $q->where('region_code', $regionCode));
        $tiles = CellApiTile::query()->when($regionCode, fn ($q) => $q->where('region_code', $regionCode))
            ->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->toBase()->pluck('aggregate', 'status');

        return [
            'accounting_note' => 'Requests are counted locally. Credits are ESTIMATES from per-endpoint rules (config opencellid.api.credit_estimates); '
                .'only dashboard reconciliations are confirmed figures. The remaining budget is an estimate, never an exact balance.',
            'limit' => [
                'configured_daily_limit' => $this->ledger->dailyLimit(),
                'reserve' => $this->ledger->reserveCredits(),
                'budget' => $this->ledger->budget(),
                'window_hours' => (int) config('opencellid.api.window_hours'),
                'dashboard_daily_limit' => $limitEntry?->dashboard_daily_limit,
                'dashboard_limit_recorded_at' => $limitEntry?->recorded_at->toIso8601ZuluString(),
                'limit_confirmed' => $limitEntry !== null && $limitEntry->dashboard_daily_limit === $this->ledger->dailyLimit()
                    && $limitEntry->recorded_at->gt($now->subDays($maxAge)),
            ],
            'estimated_used_last_24h' => $this->ledger->usedEstimate(),
            'estimated_remaining_budget' => $this->ledger->remainingEstimate(),
            'held_by_requests_in_flight' => (int) CellApiRequest::query()->where('status', CellApiRequest::RESERVED)->where('requested_at', '>=', $this->ledger->windowStart())->sum('reserved_credits'),
            'endpoints_last_24h' => $this->byEndpoint($this->ledger->windowStart(), $now->addSecond()),
            'endpoints_today_utc' => $this->byEndpoint($today, $today->addDay()),
            'estimate_rules' => config('opencellid.api.credit_estimates'),
            'dashboard_today' => $todayReconciliation ? [
                'usage_date' => $todayReconciliation->usage_date->toDateString(),
                'recorded_at' => $todayReconciliation->recorded_at->toIso8601ZuluString(),
                'credits' => $todayReconciliation->dashboard_credits,
                'requests' => $todayReconciliation->dashboard_requests,
                'endpoints' => $this->reconciler->compare($todayReconciliation),
            ] : null,
            'last_reconciliation_at' => $lastReconciliation?->recorded_at->toIso8601ZuluString(),
            'last_reconciliation_date' => $lastReconciliation?->usage_date->toDateString(),
            'failed_requests_last_24h' => CellApiRequest::query()->where('requested_at', '>=', $this->ledger->windowStart())
                ->where('status', CellApiRequest::SETTLED)->where('outcome', '!=', 'ok')->count(),
            'blocked_until' => $this->ledger->blockedUntil()?->toIso8601ZuluString(),
            'last_successful_fetch' => $lastOk ? CarbonImmutable::parse($lastOk, 'UTC')->toIso8601ZuluString() : null,
            'tiles' => [
                'completed' => (int) ($tiles[CellApiTile::COMPLETED] ?? 0),
                'partial' => (int) ($tiles[CellApiTile::PARTIAL] ?? 0),
                'split' => (int) ($tiles[CellApiTile::SPLIT] ?? 0),
                'pending' => (int) ($tiles[CellApiTile::PENDING] ?? 0) + (int) ($tiles[CellApiTile::IN_PROGRESS] ?? 0),
                'failed' => (int) ($tiles[CellApiTile::FAILED] ?? 0),
            ],
            'cells' => [
                'discovered' => (int) (clone $runs)->sum('total_rows'),
                'inserted' => (int) (clone $runs)->sum('inserted_rows'),
                'updated' => (int) (clone $runs)->sum('updated_rows'),
                'unchanged_or_kept' => (int) (clone $runs)->sum('unchanged_rows'),
                'duplicates' => (int) (clone $runs)->sum('duplicate_rows'),
                'rejected' => (int) (clone $runs)->sum('rejected_rows'),
            ],
            'runs' => [
                'total' => (clone $runs)->count(),
                'last' => (clone $runs)->latest('id')->first(['id', 'status', 'started_at', 'completed_at', 'api_requests', 'api_credits', 'error_summary'])?->toArray(),
            ],
        ];
    }

    /** @return array<string, array{requests: int, failed: int, results: int|null, estimated_credits: int, provider_credits: int|null}> */
    private function byEndpoint(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        $rows = CellApiRequest::query()->where('status', CellApiRequest::SETTLED)
            ->where('requested_at', '>=', $from)->where('requested_at', '<', $to)
            ->get(['endpoint', 'outcome', 'result_count', 'estimated_credits', 'provider_credits']);
        foreach ($rows->groupBy('endpoint') as $endpoint => $group) {
            $reported = $group->whereNotNull('provider_credits');
            $out[$endpoint] = [
                'requests' => $group->count(),
                'failed' => $group->where('outcome', '!=', 'ok')->count(),
                'results' => $endpoint === OpenCellIdClient::AREA ? (int) $group->sum('result_count') : null,
                'estimated_credits' => (int) $group->sum('estimated_credits'),
                'provider_credits' => $reported->isEmpty() ? null : (int) $reported->sum('provider_credits'),
            ];
        }
        ksort($out);

        return $out;
    }
}
