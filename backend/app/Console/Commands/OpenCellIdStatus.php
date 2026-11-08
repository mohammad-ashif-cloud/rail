<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Api\ApiUsageReport;
use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellLocation;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Domain\CellNetwork\Services\CellCache;
use App\Domain\CellNetwork\Services\CellDataQualityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('railverse:opencellid:status
    {--region= : Region code (default: OPENCELLID_DEFAULT_REGION)}
    {--reclassify : Recompute quality labels after changing config(opencellid.quality)}')]
#[Description('Show OpenCelliD import history and the data-quality report for a region')]
class OpenCellIdStatus extends Command
{
    public function handle(RegionRegistry $regions, CellDataQualityService $quality, CellCache $cache, ApiUsageReport $usage): int
    {
        try {
            $region = $this->option('region') ? $regions->get((string) $this->option('region')) : $regions->default();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        if ($this->option('reclassify')) {
            $changed = 0;
            CellLocation::query()->where('region_code', $region->code)->lazyById(2000)->each(function (CellLocation $c) use (&$changed) {
                $label = CellQuality::classify($c->sample_count, $c->estimated_range_m);
                if ($label !== $c->quality) {
                    $c->update(['quality' => $label]);
                    $changed++;
                }
            });
            $cache->invalidate();
            $this->info("Quality labels recomputed: {$changed} changed.");
        }

        $this->info('Recent imports');
        $this->table(
            ['id', 'mode', 'status', 'snapshot', 'file', 'sha-256', 'read', 'ins', 'upd', 'same', 'dup', 'rej', 'outside', 'completed'],
            CellDatasetImport::query()->where('region_code', $region->code)->latest('id')->limit(10)->get()->map(fn ($i) => [
                $i->id, $i->mode, $i->status, $i->snapshot_date?->toDateString(), $i->original_filename, substr($i->file_checksum, 0, 12).'…',
                $i->total_rows, $i->inserted_rows, $i->updated_rows, $i->unchanged_rows, $i->duplicate_rows, $i->rejected_rows,
                $i->out_of_region_rows, $i->completed_at?->toDateTimeString() ?? ($i->error_summary ? 'error: '.mb_substr($i->error_summary, 0, 40) : ''),
            ])->all(),
        );

        $stats = $quality->statistics($region);
        $this->info("Data quality: {$region->name} — ".number_format($stats['total_cells']).' cells');
        foreach (['by_radio' => 'Radio', 'by_quality' => 'Quality (RailVerse label)', 'by_sample_count' => 'Samples', 'by_estimated_range_m' => 'Estimated range (m)'] as $key => $title) {
            $rows = $key === 'by_radio' ? collect($stats[$key])->map(fn ($r) => [$r['radio_type'], $r['count']]) : collect($stats[$key])->map(fn ($n, $k) => [$k, $n]);
            $this->table([$title, 'cells'], $rows->values()->all());
        }
        $this->table(['Freshness (source last update)', 'cells'], collect($stats['freshness']['updated_within'])->map(fn ($n, $k) => [str_replace('_', ' ', $k), $n])->values()->all());
        $this->line("Operators (MCC/MNC pairs): {$stats['operators']}; stored cells outside the region boundary: {$stats['outside_region']}");
        if ($stats['not_in_latest_full_export'] !== null) {
            $this->line("Cells not in the latest full export (kept, not deleted): {$stats['not_in_latest_full_export']}");
        }

        $api = $usage->report($region->code);
        $this->info('API usage (requests are counted; credits are ESTIMATES unless confirmed on the dashboard)');
        $rows = [];
        foreach ([...array_keys($api['endpoints_last_24h']), ...array_keys($api['endpoints_today_utc'])] as $endpoint) {
            $d = $api['endpoints_last_24h'][$endpoint] ?? ['requests' => 0, 'failed' => 0, 'estimated_credits' => 0];
            $t = $api['endpoints_today_utc'][$endpoint] ?? ['requests' => 0, 'estimated_credits' => 0];
            $c = $api['dashboard_today']['endpoints'][$endpoint] ?? null;
            $rows[$endpoint] = [$endpoint, "{$d['requests']} ({$d['failed']} failed)", "~{$d['estimated_credits']}", $t['requests'], "~{$t['estimated_credits']}",
                $c ? "{$c['dashboard_requests']} / {$c['dashboard_credits']}" : '—'];
        }
        $this->table(['endpoint', 'requests 24 h', 'est. credits 24 h', 'requests today (UTC)', 'est. credits today', 'dashboard today (req / credits)'], array_values($rows));
        $limit = $api['limit'];
        $this->table(['', ''], [
            ['configured daily limit / reserve / budget', "{$limit['configured_daily_limit']} / {$limit['reserve']} / {$limit['budget']}"],
            ['limit confirmed on dashboard', $limit['limit_confirmed'] ? "yes ({$limit['dashboard_daily_limit']}, {$limit['dashboard_limit_recorded_at']})"
                : 'NO: record the dashboard limit with railverse:opencellid:reconcile --daily-limit=...'],
            ['estimated used, rolling 24 h', "~{$api['estimated_used_last_24h']} (incl. {$api['held_by_requests_in_flight']} held by unfinished requests)"],
            ['estimated remaining budget', "~{$api['estimated_remaining_budget']} (estimate, not an exact balance)"],
            ['dashboard credits today (confirmed)', $api['dashboard_today'] ? "{$api['dashboard_today']['credits']} (entered {$api['dashboard_today']['recorded_at']})" : 'not entered'],
            ['last dashboard reconciliation', $api['last_reconciliation_at'] ? "{$api['last_reconciliation_at']} (for {$api['last_reconciliation_date']})" : 'never'],
            ['paused by provider limit until', $api['blocked_until'] ?? '—'],
            ['last successful fetch', $api['last_successful_fetch'] ?? '—'],
            ['tiles: completed, count verified (exact)', $api['tiles']['completed_verified']],
            ['tiles: completed, NOT verified (short first page, no count)', $api['tiles']['completed_unverified']],
            ['tiles: completed with tolerance gap', "{$api['tiles']['completed_with_tolerance_gap']} ({$api['discrepancies']['tolerance_gap']['missing_cells']} cells short)"],
            ['tiles: completed with count excess', "{$api['tiles']['completed_with_count_excess']} ({$api['discrepancies']['count_excess']['extra_cells']} extra cells, {$api['discrepancies']['count_excess']['significant_tiles']} significant)"],
            ['tiles: partial with known gap (not complete)', "{$api['known_gaps']['tiles']} ({$api['known_gaps']['missing_cells']} cells short; refetch with --refresh-gaps)"],
            ['tiles: partial / split / pending / failed', implode(' / ', [$api['tiles']['partial'], $api['tiles']['split'], $api['tiles']['pending'], $api['tiles']['failed']])],
            ['dashboard excess counted in the budget', "~{$api['dashboard_excess_counted']}"],
            ['cells discovered / inserted / updated', "{$api['cells']['discovered']} / {$api['cells']['inserted']} / {$api['cells']['updated']}"],
            ['duplicates / rejected', "{$api['cells']['duplicates']} / {$api['cells']['rejected']}"],
        ]);
        $this->line($api['accounting_note']);

        return self::SUCCESS;
    }
}
