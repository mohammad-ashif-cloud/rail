<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Records usage totals the owner reads on the OpenCelliD dashboard for a day and compares them with the local log.
 * The comparison is evidence for the per-endpoint estimates; it never changes config by itself. Dashboard credits
 * above the local estimate count against the budget from then on (CreditLedger).
 */
class CreditReconciler
{
    /** Short names the dashboard uses → endpoint paths. */
    public const ENDPOINTS = [
        'getinarea' => OpenCellIdClient::AREA,
        'getinareasize' => OpenCellIdClient::AREA_SIZE,
        'get' => OpenCellIdClient::GET,
    ];

    public static function endpoint(string $name): string
    {
        $key = strtolower(trim(basename(str_replace('\\', '/', $name))));

        return self::ENDPOINTS[$key] ?? throw new InvalidArgumentException("Unknown endpoint \"{$name}\" (use getInArea, getInAreaSize or get).");
    }

    /**
     * @param  array<string, array{requests: int, credits: int}>  $endpoints  keyed by endpoint name or path
     */
    public function record(CarbonImmutable $date, array $endpoints, ?int $dailyLimit, ?string $note, ?int $userId,
        ?int $correctsId = null, ?string $correctionReason = null): CellApiUsageReconciliation
    {
        $corrected = $correctsId !== null ? $this->correctable($correctsId, $date, $correctionReason) : null;
        if ($date->isAfter(CarbonImmutable::now('UTC')->startOfDay())) {
            throw new InvalidArgumentException('The usage date cannot be in the future.');
        }
        if ($endpoints === []) {
            throw new InvalidArgumentException('Enter at least one endpoint total.');
        }
        $dashboard = [];
        foreach ($endpoints as $name => $totals) {
            $path = self::endpoint((string) $name);
            $dashboard[$path] = ['requests' => (int) $totals['requests'], 'credits' => (int) $totals['credits']];
            if ($dashboard[$path]['requests'] < 0 || $dashboard[$path]['credits'] < 0) {
                throw new InvalidArgumentException('Totals cannot be negative.');
            }
        }
        $local = $this->local($date);

        $entry = CellApiUsageReconciliation::query()->create([
            'usage_date' => $date->toDateString(),
            'dashboard_requests' => array_sum(array_column($dashboard, 'requests')),
            'dashboard_credits' => array_sum(array_column($dashboard, 'credits')),
            'dashboard_endpoints' => $dashboard,
            'dashboard_daily_limit' => $dailyLimit,
            'local_requests' => array_sum(array_column($local, 'requests')),
            'local_estimated_credits' => array_sum(array_column($local, 'estimated_credits')),
            'local_endpoints' => $local,
            'note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'recorded_by' => $userId,
            'recorded_at' => CarbonImmutable::now(),
            'corrects_id' => $corrected?->id,
            'correction_reason' => $corrected ? mb_substr(trim((string) $correctionReason), 0, 500) : null,
        ]);
        // The replaced entry is kept, marked as superseded, so the history shows what was corrected and why.
        $corrected?->update(['superseded_by' => $entry->id]);

        return $entry;
    }

    /**
     * An entry may only be replaced explicitly: same day, not already replaced, with a reason. This is the only way an
     * established dashboard excess can go down.
     */
    private function correctable(int $id, CarbonImmutable $date, ?string $reason): CellApiUsageReconciliation
    {
        $entry = CellApiUsageReconciliation::query()->find($id) ?? throw new InvalidArgumentException("No dashboard entry #{$id}.");
        if ($entry->usage_date->toDateString() !== $date->toDateString()) {
            throw new InvalidArgumentException("Entry #{$id} is for {$entry->usage_date->toDateString()}, not {$date->toDateString()}.");
        }
        if ($entry->superseded_by !== null) {
            throw new InvalidArgumentException("Entry #{$id} was already corrected by #{$entry->superseded_by}.");
        }
        if (mb_strlen(trim((string) $reason)) < 5) {
            throw new InvalidArgumentException('A correction needs a reason (at least 5 characters).');
        }

        return $entry;
    }

    /**
     * Local log for one UTC day, per endpoint: requests sent, how many returned results, results, estimated credits.
     *
     * @return array<string, array{requests: int, non_empty_requests: int, results: int, estimated_credits: int, failed: int}>
     */
    public function local(CarbonImmutable $date): array
    {
        $rows = CellApiRequest::query()
            ->where('status', CellApiRequest::SETTLED)
            ->where('requested_at', '>=', $date->startOfDay())->where('requested_at', '<', $date->startOfDay()->addDay())
            ->get(['endpoint', 'outcome', 'result_count', 'estimated_credits']);

        $out = [];
        foreach ($rows->groupBy('endpoint') as $endpoint => $group) {
            $out[$endpoint] = [
                'requests' => $group->count(),
                'non_empty_requests' => $group->where('outcome', 'ok')->filter(fn ($r) => (int) $r->result_count > 0)->count(),
                'results' => $endpoint === OpenCellIdClient::AREA ? (int) $group->sum('result_count') : $group->where('outcome', 'ok')->count(),
                'estimated_credits' => (int) $group->sum('estimated_credits'),
                'failed' => $group->where('outcome', '!=', 'ok')->count(),
            ];
        }

        return $out;
    }

    /**
     * Dashboard vs local per endpoint, with the observed ratios (evidence for the estimates, not new tariffs).
     *
     * @return array<string, array<string, int|float|null>>
     */
    public function compare(CellApiUsageReconciliation $r): array
    {
        $out = [];
        foreach (array_unique([...array_keys($r->dashboard_endpoints), ...array_keys($r->local_endpoints)]) as $endpoint) {
            $d = $r->dashboard_endpoints[$endpoint] ?? ['requests' => 0, 'credits' => 0];
            $l = $r->local_endpoints[$endpoint] ?? ['requests' => 0, 'non_empty_requests' => 0, 'results' => 0, 'estimated_credits' => 0, 'failed' => 0];
            $out[$endpoint] = [
                'dashboard_requests' => $d['requests'],
                'dashboard_credits' => $d['credits'],
                'local_requests' => $l['requests'],
                'local_non_empty_requests' => $l['non_empty_requests'],
                'local_results' => $l['results'],
                'local_estimated_credits' => $l['estimated_credits'],
                'credit_difference' => $d['credits'] - $l['estimated_credits'],
                'observed_credits_per_request' => $d['requests'] > 0 ? round($d['credits'] / $d['requests'], 2) : null,
                'observed_credits_per_result' => $endpoint === OpenCellIdClient::AREA && $l['results'] > 0 ? round($d['credits'] / $l['results'], 3) : null,
            ];
        }

        return $out;
    }
}
