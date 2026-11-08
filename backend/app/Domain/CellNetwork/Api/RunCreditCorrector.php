<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use Illuminate\Support\Facades\DB;

/**
 * Re-derives `api_credits` of API runs from their request log (sum of settled estimated_credits). Needed once because
 * the 2026-11-06 credit migration re-estimated the log but not the run totals (run #1 kept 15 old-model credits for its
 * first invocation: 4,194 instead of 4,409). Idempotent: a run that already matches its log is left alone; every
 * change is written to cell_data_corrections. Only API runs with logged requests are considered; CSV imports and
 * cell records are never touched.
 */
class RunCreditCorrector
{
    /** @return list<array{import_id: int, old: int, new: int}> */
    public function correct(): array
    {
        $changes = [];
        $totals = CellApiRequest::query()->where('status', CellApiRequest::SETTLED)->whereNotNull('import_id')
            ->groupBy('import_id')->selectRaw('import_id, SUM(estimated_credits) as credits')->pluck('credits', 'import_id');

        foreach (CellDatasetImport::query()->where('mode', CellDatasetImport::API)->whereIn('id', $totals->keys())->get() as $run) {
            $logged = (int) $totals[$run->id];
            $old = (int) $run->api_credits;
            if ($old === $logged) {
                continue;
            }
            DB::transaction(function () use ($run, $logged) {
                CellDataCorrection::log('cell_dataset_imports', $run->id, 'api_credits', $run->api_credits, $logged,
                    'Re-derived from cell_api_requests.estimated_credits (settled rows) after the per-endpoint credit model; '
                    .'the earlier value mixed old one-credit-per-request totals with new estimates.');
                $run->update(['api_credits' => $logged]);
            });
            $changes[] = ['import_id' => $run->id, 'old' => $old, 'new' => $logged];
        }

        return $changes;
    }
}
