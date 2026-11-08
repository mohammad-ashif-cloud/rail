<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Request history and ESTIMATED credit budget for the OpenCelliD API (docs/opencellid-api-acquisition.md
 * "Credit accounting").
 *
 * - Known: the HTTP requests RailVerse sent (one cell_api_requests row each, never with the key).
 * - Estimated: credits per request from config opencellid.api.credit_estimates (per endpoint, per returned result).
 * - Provider-reported: stored when a response ever carries a cost (none does today).
 * - Confirmed: dashboard totals entered by the owner (CellApiUsageReconciliation). Usage the dashboard shows beyond
 *   the local estimate for a day (e.g. requests made outside RailVerse) is added to the estimate.
 *
 * Every request first RESERVES its worst case under a lock, so concurrent commands cannot together overrun the
 * budget, and is SETTLED with its estimate once answered. Remaining credit is never presented as exact.
 */
class CreditLedger
{
    private const LOCK = 'opencellid:credit-ledger';

    public function dailyLimit(): int
    {
        return max(0, (int) config('opencellid.api.daily_credit_limit'));
    }

    public function reserveCredits(): int
    {
        return max(0, (int) config('opencellid.api.credit_reserve'));
    }

    /** Credits RailVerse lets itself use per rolling window: limit − reserve. */
    public function budget(): int
    {
        return max(0, $this->dailyLimit() - $this->reserveCredits());
    }

    /** Worst case for one request: what is held before sending. */
    public function worstCase(string $endpoint, array $query): int
    {
        $rule = $this->rule($endpoint);
        if ($rule === null) {
            return (int) config('opencellid.api.unknown_endpoint_credits');
        }
        $results = match ($endpoint) {
            OpenCellIdClient::AREA => (int) ($query['limit'] ?? config('opencellid.api.max_area_results')),
            default => 1,
        };

        return (int) $rule['per_request'] + (int) $rule['per_result'] * $results;
    }

    /** @return array{credits: int, basis: string} the estimate for an answered (or failed) request */
    public function estimate(string $endpoint, ApiCallResult $result): array
    {
        $rule = $this->rule($endpoint);
        if ($rule === null) {
            return ['credits' => (int) config('opencellid.api.unknown_endpoint_credits'), 'basis' => 'estimate:unknown_endpoint'];
        }
        if (! $result->ok()) {
            return ['credits' => max((int) config('opencellid.api.failed_request_credits'), (int) $rule['per_request']), 'basis' => 'estimate:failed_request'];
        }
        $results = $this->resultCount($endpoint, $result->body) ?? 0;
        // Only getInArea is charged per returned item; a count or a lookup is one answer.
        $perResultUnits = $endpoint === OpenCellIdClient::AREA ? $results : 0;

        return ['credits' => (int) $rule['per_request'] + (int) $rule['per_result'] * $perResultUnits, 'basis' => $endpoint === OpenCellIdClient::AREA ? 'estimate:per_result' : 'estimate:per_request'];
    }

    /**
     * Estimated credits used in the rolling window: settled estimates + held reservations (in flight, or stale after a
     * crash, counted at their worst case) + dashboard usage beyond the local estimate for days in the window.
     */
    public function usedEstimate(): int
    {
        $start = $this->windowStart();
        $settled = (int) CellApiRequest::query()->where('requested_at', '>=', $start)->where('status', CellApiRequest::SETTLED)->sum('estimated_credits');
        $held = (int) CellApiRequest::query()->where('requested_at', '>=', $start)->where('status', CellApiRequest::RESERVED)->sum('reserved_credits');

        return $settled + $held + $this->unloggedDashboardCredits($start);
    }

    public function remainingEstimate(): int
    {
        return max(0, $this->budget() - $this->usedEstimate());
    }

    /**
     * Holds the worst case for one request, or throws InsufficientCredits. Atomic across processes (cache lock), so
     * two commands cannot both take the last credits.
     */
    public function reserve(string $endpoint, array $query, ?int $importId, ?int $tileId): CellApiRequest
    {
        $needed = $this->worstCase($endpoint, $query);

        return Cache::lock(self::LOCK, 10)->block(5, function () use ($endpoint, $query, $importId, $tileId, $needed) {
            $remaining = $this->remainingEstimate();
            if ($remaining < $needed) {
                throw new InsufficientCredits($needed, $remaining);
            }

            return CellApiRequest::query()->create([
                'import_id' => $importId,
                'tile_id' => $tileId,
                'endpoint' => $endpoint,
                'params' => $this->safeParams($query),
                'outcome' => 'pending',
                'status' => CellApiRequest::RESERVED,
                'reserved_credits' => $needed,
                'estimated_credits' => 0,
                'requested_at' => CarbonImmutable::now(),
            ]);
        });
    }

    /** Records the answer and replaces the reservation with the estimate. @return int estimated credits */
    public function settle(CellApiRequest $request, ApiCallResult $result): int
    {
        $estimate = $this->estimate($request->endpoint, $result);
        $request->update([
            'status' => CellApiRequest::SETTLED,
            'http_status' => $result->httpStatus,
            'app_error_code' => $result->appErrorCode,
            'outcome' => $result->outcome,
            'result_count' => $result->ok() ? $this->resultCount($request->endpoint, $result->body) : null,
            'estimated_credits' => $estimate['credits'],
            'provider_credits' => $result->providerCredits,
            'credit_basis' => $estimate['basis'],
            'duration_ms' => $result->durationMs,
        ]);

        return $estimate['credits'];
    }

    /** The request was never sent (e.g. refused locally): release the hold. */
    public function cancel(CellApiRequest $request): void
    {
        $request->update(['status' => CellApiRequest::CANCELLED, 'outcome' => 'not_sent', 'estimated_credits' => 0]);
    }

    /** Until when no request may be sent after the provider reported its daily limit; null when free. */
    public function blockedUntil(): ?CarbonImmutable
    {
        $last = CellApiRequest::query()->where('outcome', 'daily_limit')->max('requested_at');
        if ($last === null) {
            return null;
        }
        $until = CarbonImmutable::parse($last, 'UTC')->addSeconds((int) config('opencellid.api.rate_limit_cooldown_seconds'));

        return $until->isFuture() ? $until : null;
    }

    /** When the oldest charged request in the window expires, i.e. the earliest time more budget frees up. */
    public function nextCreditAt(): ?CarbonImmutable
    {
        $oldest = CellApiRequest::query()->where('requested_at', '>=', $this->windowStart())
            ->where(fn ($q) => $q->where('estimated_credits', '>', 0)->orWhere('status', CellApiRequest::RESERVED))->min('requested_at');

        return $oldest ? CarbonImmutable::parse($oldest, 'UTC')->addHours((int) config('opencellid.api.window_hours')) : null;
    }

    /** @return array{per_request: int, per_result: int, basis: string}|null */
    public function rule(string $endpoint): ?array
    {
        $rule = config("opencellid.api.credit_estimates.{$endpoint}");

        return is_array($rule) ? $rule : null;
    }

    public function windowStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours((int) config('opencellid.api.window_hours'));
    }

    /**
     * For each dashboard day overlapping the window: the largest excess of dashboard credits over the local estimate
     * among that day's active entries (requests made outside RailVerse, or estimates that were too low). Counted in
     * full (conservative) and monotonic: a delayed, lower snapshot never reduces it (CellApiUsageReconciliation).
     */
    public function unloggedDashboardCredits(?CarbonImmutable $start = null): int
    {
        return array_sum(CellApiUsageReconciliation::excessPerDate(($start ?? $this->windowStart())->startOfDay()));
    }

    private function safeParams(array $query): array
    {
        unset($query['key']);
        if (isset($query['BBOX']) && is_array($query['BBOX'])) {
            $query['BBOX'] = implode(',', [$query['BBOX']['min_lat'], $query['BBOX']['min_lng'], $query['BBOX']['max_lat'], $query['BBOX']['max_lng']]);
        }

        return $query;
    }

    private function resultCount(string $endpoint, ?array $body): ?int
    {
        return match ($endpoint) {
            OpenCellIdClient::AREA => count($body['cells'] ?? []),
            OpenCellIdClient::AREA_SIZE => isset($body['count']) ? (int) $body['count'] : null,
            default => 1,
        };
    }
}
