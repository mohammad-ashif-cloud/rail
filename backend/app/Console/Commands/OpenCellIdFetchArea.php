<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Api\AreaCollector;
use App\Domain\CellNetwork\Api\StopRun;
use App\Domain\CellNetwork\Enums\RadioType;
use App\Domain\CellNetwork\Enums\TileStatus;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

#[Signature('railverse:opencellid:fetch-area
    {--region= : Region code from config/opencellid.php (default: OPENCELLID_DEFAULT_REGION)}
    {--mcc= : Only this mobile country code (API parameter mcc)}
    {--mnc= : Only this mobile network code (API parameter mnc)}
    {--radio= : Only GSM, UMTS, LTE, NR, NBIOT or CDMA (API parameter radio)}
    {--max-credits= : Spend at most this many credits in this invocation}
    {--tile-size= : Tile side in km (max 2; default from config)}
    {--corridor-km= : Only tiles within this distance of the railway network}
    {--resume : Continue the unfinished run for these settings}
    {--force : Start over: re-query tiles already completed for these settings}
    {--refresh-gaps : Also fetch tiles marked partial_with_known_gap again}
    {--dry-run : Plan the tiles and estimate credits without any API request}')]
#[Description('Collect cell locations for a region through the OpenCelliD area API (docs/opencellid-api-acquisition.md)')]
class OpenCellIdFetchArea extends Command
{
    public function handle(AreaCollector $collector, RegionRegistry $regions): int
    {
        try {
            $region = $this->option('region') ? $regions->get((string) $this->option('region')) : $regions->default();
            $filters = $this->filters();
            $tileKm = $this->option('tile-size') !== null ? (float) $this->option('tile-size') : (float) config('opencellid.area_fetch.default_tile_km');
            $corridorKm = $this->option('corridor-km') !== null ? (float) $this->option('corridor-km') : null;
            if ($corridorKm !== null && ($corridorKm <= 0 || $corridorKm > 20)) {
                throw new InvalidArgumentException('--corridor-km must be between 0 and 20.');
            }
            $maxCredits = $this->option('max-credits') !== null ? (int) $this->option('max-credits') : null;
            if ($maxCredits !== null && $maxCredits < 1) {
                throw new InvalidArgumentException('--max-credits must be at least 1.');
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $lock = Cache::lock('opencellid:import', 6 * 3600);
        if (! $dryRun && ! $lock->get()) {
            $this->error('Another OpenCelliD import or fetch is running.');

            return self::FAILURE;
        }
        try {
            $this->info(sprintf('%s area fetch for %s%s', $dryRun ? 'Planning' : 'Starting', $region->code, $filters ? ' ('.http_build_query($filters, '', ', ').')' : ''));
            $report = $collector->run($region, $filters, $tileKm, $corridorKm, $maxCredits, (bool) $this->option('resume'),
                (bool) $this->option('force'), $dryRun, $this->output->isVerbose() ? fn (string $m) => $this->line($m) : null,
                (bool) $this->option('refresh-gaps'));
        } catch (StopRun|InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $dryRun) {
                $lock->release();
            }
        }

        if (in_array($report->status, ['dry_run', 'refused'], true)) {
            $report->status === 'refused' ? $this->warn($report->message) : $this->info($report->message);

            return $report->status === 'refused' ? self::FAILURE : self::SUCCESS;
        }

        $this->line("Run #{$report->importId}: {$report->status}. Budget left (rolling 24 h, estimate): ~{$report->budgetRemaining} credits.");
        $now = $report->invocation();
        $run = $report->runTotals();
        $row = fn (string $label, string $key) => [$label, number_format($now[$key]), number_format($run[$key])];
        $this->table(['', 'This invocation', "Run #{$report->importId} total"], [
            $row('requests', 'requests'),
            $row('failed requests', 'failed_requests'),
            $row('estimated credits', 'credits'),
            $row('cells returned', 'cells_returned'),
            $row('inserted', 'inserted'),
            $row('updated', 'updated'),
            $row('unchanged', 'unchanged'),
            $row('kept (export record has precedence)', 'kept_export'),
            $row('duplicates', 'duplicates'),
            $row('rejected', 'rejected'),
            $row('outside region', 'out_of_region'),
        ]);
        $this->table(['Tiles this invocation', ''], [
            ['processed', $report->tilesProcessed],
            ['completed, count verified (exact)', $report->tilesVerified],
            ['completed, not verified (short first page)', $report->tilesUnverified],
            ['completed with tolerance gap', "{$report->tilesToleranceGap} ({$report->toleranceGapCells} cells short)"],
            ['completed with count excess', "{$report->tilesCountExcess} ({$report->countExcessCells} extra cells)"],
            ['partial with known gap', "{$report->tilesKnownGap} ({$report->knownGapCells} cells short of the counts)"],
            ['split', $report->tilesSplit],
            ['partial (smallest size)', $report->tilesPartial],
            ['failed', $report->tilesFailed],
            ['queued again by --refresh-gaps', $report->tilesRefreshQueued],
        ]);
        $this->table(['Tiles of this grid (all runs)', 'count'], [
            ...collect($report->tilesByStatus)->map(fn ($n, $status) => [TileStatus::tryFrom($status)?->label() ?? $status, $n])->values()->all(),
            ['planned root tiles / newly created', "{$report->tilesPlanned} / {$report->tilesCreated}"],
        ]);
        if (($report->tilesByStatus['partial_with_known_gap'] ?? 0) > 0) {
            $this->line('Known-gap tiles are stored but not verified complete; fetch them again with --refresh-gaps.');
        }
        if ($report->message) {
            $report->status === CellDatasetImport::FAILED ? $this->error($report->message) : $this->warn($report->message);
        }

        return $report->status === CellDatasetImport::FAILED ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{mcc?: int, mnc?: int, radio?: string} */
    private function filters(): array
    {
        $filters = [];
        foreach (['mcc' => [200, 799], 'mnc' => [0, 32767]] as $name => [$min, $max]) {
            $value = $this->option($name);
            if ($value === null) {
                continue;
            }
            if (! ctype_digit((string) $value) || (int) $value < $min || (int) $value > $max) {
                throw new InvalidArgumentException("--{$name} must be an integer between {$min} and {$max}.");
            }
            $filters[$name] = (int) $value;
        }
        if ($this->option('radio') !== null) {
            $radio = RadioType::normalize((string) $this->option('radio')) ?? throw new InvalidArgumentException('--radio must be GSM, UMTS, LTE, NR, NBIOT or CDMA.');
            $filters['radio'] = $radio->value;
        }

        return $filters;
    }
}
