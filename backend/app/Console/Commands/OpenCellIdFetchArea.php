<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Api\AreaCollector;
use App\Domain\CellNetwork\Api\StopRun;
use App\Domain\CellNetwork\Enums\RadioType;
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
                (bool) $this->option('force'), $dryRun, $this->output->isVerbose() ? fn (string $m) => $this->line($m) : null);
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

        $this->table(['', ''], [
            ['run id', $report->importId],
            ['status', $report->status],
            ['tiles planned / newly created', "{$report->tilesPlanned} / {$report->tilesCreated}"],
            ['tiles processed (completed, split, partial, failed)', "{$report->tilesProcessed} ({$report->tilesCompleted}, {$report->tilesSplit}, {$report->tilesPartial}, {$report->tilesFailed})"],
            ['credits this invocation', $report->credits],
            ['requests in run (failed)', "{$report->requests} ({$report->failedRequests})"],
            ['budget left (rolling 24 h)', $report->budgetRemaining],
            ['cells returned in run', number_format($report->cellsReturned)],
            ['inserted / updated / unchanged', "{$report->inserted} / {$report->updated} / {$report->unchanged}"],
            ['kept (export record has precedence)', $report->keptExport],
            ['duplicates / rejected / outside region', "{$report->duplicates} / {$report->rejected} / {$report->outOfRegion}"],
        ]);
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
