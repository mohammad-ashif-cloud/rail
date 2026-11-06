<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Import\RowValidator;
use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiTile;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Regions\Region;
use App\Domain\CellNetwork\Services\CellCache;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Sleep;

/**
 * Collects cells for a region through cell/getInArea, tile by tile (docs/opencellid-api-acquisition.md).
 *
 * Per tile: fetch the first page (≤ 50). Fewer than 50 → the tile is done with one request. A full page → ask
 * getInAreaSize for the total; above max_paged_count the tile is split into quadrants (results can reorder between
 * pages, so deep paging is avoided), otherwise it is paged with offset. Every page is validated, written and the
 * progress saved, so an interruption loses at most one page. Unique cells below the count (beyond a tolerance) mean
 * the result set moved while paging: the tile is split, or marked partial at the smallest size.
 *
 * Credits: every request first holds its worst-case ESTIMATED cost (CreditLedger::reserve) and is refused when the
 * rolling estimated budget or the run's own cap cannot cover it; once answered, the hold becomes the estimate. A 429 /
 * code 7 stops the run at once (no retry). An authentication error fails the run. Transient errors are retried with
 * backoff, each attempt reserved and estimated.
 */
class AreaCollector
{
    private AreaFetchReport $report;

    private ?CellDatasetImport $import = null;

    private Region $region;

    private ?RailCorridor $corridor = null;

    private array $filters = [];

    private int $runCreditCap = PHP_INT_MAX;

    /** Credits a resumed run had already spent before this invocation. */
    private int $baseCredits = 0;

    /** @var array<string, true> identities returned earlier in this run (cross-tile duplicates) */
    private array $runSeen = [];

    private Closure $progress;

    public function __construct(
        private readonly OpenCellIdClient $client,
        private readonly CreditLedger $ledger,
        private readonly TileGrid $grid,
        private readonly ApiRecordMapper $mapper,
        private readonly ApiCellWriter $writer,
        private readonly CellCache $cache,
    ) {}

    /**
     * @param  array{mcc?: ?int, mnc?: ?int, radio?: ?string}  $filters
     */
    public function run(Region $region, array $filters, float $tileKm, ?float $corridorKm, ?int $maxCredits, bool $resume, bool $force, bool $dryRun, ?Closure $progress = null): AreaFetchReport
    {
        $this->report = new AreaFetchReport;
        $this->region = $region;
        $this->filters = array_filter($filters, fn ($v) => $v !== null && $v !== '');
        $this->progress = $progress ?? fn () => null;
        $this->runCreditCap = $maxCredits ?? PHP_INT_MAX;
        $this->corridor = $corridorKm ? RailCorridor::forRegion($region, $corridorKm) : null;
        $gridHash = $this->gridHash($tileKm, $corridorKm);

        $plan = $this->grid->plan($region, $tileKm, $this->corridor);
        $this->report->tilesPlanned = count($plan);
        $this->report->budgetRemaining = $this->ledger->remainingEstimate();

        if ($dryRun) {
            return $this->dryRun($region, $gridHash, $plan);
        }
        $this->client->configured() || throw new StopRun(false, 'The OpenCelliD API is not configured (OPENCELLID_ENABLED and OPENCELLID_API_KEY).');

        $unfinished = CellDatasetImport::query()
            ->where(['source' => config('opencellid.source'), 'region_code' => $region->code, 'mode' => CellDatasetImport::API])
            ->whereIn('status', [CellDatasetImport::RUNNING, CellDatasetImport::PAUSED, CellDatasetImport::FAILED])
            ->where('file_checksum', hash('sha256', $gridHash))
            ->latest('id')->first();
        if ($unfinished && ! $resume && ! $force) {
            $this->report->status = 'refused';
            $this->report->message = "Run #{$unfinished->id} for these settings is {$unfinished->status}. Continue it with --resume, or start over with --force.";

            return $this->report;
        }

        $this->report->tilesCreated = $this->grid->ensure($region, $gridHash, $plan);
        if ($force) {
            $this->resetGrid($region, $gridHash);
            $unfinished?->update(['status' => CellDatasetImport::FAILED, 'error_summary' => 'Superseded by a forced new run.']);
        }
        $this->import = $resume && $unfinished ? $unfinished : CellDatasetImport::query()->create([
            'source' => config('opencellid.source'),
            'region_code' => $region->code,
            'mode' => CellDatasetImport::API,
            'acquisition_method' => AcquisitionMethod::AreaApi->value,
            'filters' => [...$this->filters, 'tile_km' => $tileKm, 'corridor_km' => $corridorKm, 'grid_hash' => $gridHash],
            'snapshot_date' => CarbonImmutable::now()->startOfDay(),
            'original_filename' => 'api:cell/getInArea',
            'file_checksum' => hash('sha256', $gridHash),
            'status' => CellDatasetImport::RUNNING,
            'started_at' => now(),
        ]);
        $this->import->update(['status' => CellDatasetImport::RUNNING, 'error_summary' => null]);
        $this->report->importId = $this->import->id;
        $this->restoreCounters();

        try {
            $this->processTiles($region, $gridHash);
            $this->finish(CellDatasetImport::COMPLETED, null);
        } catch (StopRun $stop) {
            $this->finish($stop->pause ? CellDatasetImport::PAUSED : CellDatasetImport::FAILED, $stop->getMessage());
        }

        return $this->report;
    }

    private function processTiles(Region $region, string $gridHash): void
    {
        $consecutiveFailures = 0;
        // A tile that fails is retried by a later run, not again in this one.
        $failedThisRun = [];
        $maxTileFailures = (int) config('opencellid.api.max_tile_failures');
        while (true) {
            $tile = CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash])
                ->where(fn ($q) => $q->whereIn('status', [CellApiTile::PENDING, CellApiTile::IN_PROGRESS])
                    ->orWhere(fn ($q) => $q->where('status', CellApiTile::FAILED)->where('failures', '<', $maxTileFailures)))
                ->when($failedThisRun, fn ($q) => $q->whereNotIn('id', $failedThisRun))
                // Unfinished first, then breadth-first, then grid order.
                ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")
                ->orderBy('depth')->orderBy('id')
                ->first();
            if ($tile === null) {
                return;
            }
            $this->report->tilesProcessed++;
            try {
                $this->processTile($tile);
                $consecutiveFailures = 0;
            } catch (TileFailed $e) {
                $tile->update(['status' => CellApiTile::FAILED, 'failures' => $tile->failures + 1, 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
                $this->report->tilesFailed++;
                $failedThisRun[] = $tile->id;
                if (++$consecutiveFailures >= (int) config('opencellid.api.max_consecutive_tile_failures')) {
                    throw new StopRun(true, "{$consecutiveFailures} tiles failed in a row; the API may be down. Resume later with --resume.");
                }
            }
            $this->saveProgress();
        }
    }

    private function processTile(CellApiTile $tile): void
    {
        $tile->update(['status' => CellApiTile::IN_PROGRESS]);
        $seen = $tile->seen();
        $limit = (int) config('opencellid.api.max_area_results');
        $cfg = config('opencellid.area_fetch');

        if ($tile->next_offset === 0 && $tile->expected_count === null) {
            $cells = $this->page($tile, 0, $seen);
            if (count($cells) < $limit) {
                $this->complete($tile, CellApiTile::COMPLETED, count($cells));

                return;
            }
            $total = $this->request(OpenCellIdClient::AREA_SIZE, ['BBOX' => $tile->box(), ...$this->filters], $tile);
            $tile->update(['expected_count' => (int) ($total['count'] ?? 0)]);
        }
        // Also reached when a run paused right after counting.
        if ($tile->expected_count > (int) $cfg['max_paged_count'] && $this->grid->canSplit($tile)) {
            $this->splitTile($tile, "{$tile->expected_count} cells: split instead of paging.");

            return;
        }

        while ($tile->next_offset < (int) $tile->expected_count) {
            $cells = $this->page($tile, $tile->next_offset, $seen);
            if ($cells === []) {
                break;
            }
        }

        $unique = count($seen);
        $expected = (int) $tile->expected_count;
        $tolerance = max((int) $cfg['count_tolerance_min'], (int) ceil($expected * (float) $cfg['count_tolerance_percent'] / 100));
        if ($expected - $unique <= $tolerance) {
            $this->complete($tile, CellApiTile::COMPLETED, $unique);
        } elseif ($this->grid->canSplit($tile)) {
            // The result set changed while paging: smaller boxes need fewer pages.
            $this->splitTile($tile, "Counted {$expected} but received {$unique} unique cells: split.");
        } else {
            $tile->update(['last_error' => "Counted {$expected} but received {$unique} unique cells at the smallest tile size."]);
            $this->complete($tile, CellApiTile::PARTIAL, $unique);
            $this->report->tilesPartial++;
        }
    }

    /** One getInArea page: request, validate, write, save progress. @return list<array> the raw cells */
    private function page(CellApiTile $tile, int $offset, array &$seen): array
    {
        $limit = (int) config('opencellid.api.max_area_results');
        $body = $this->request(OpenCellIdClient::AREA, ['BBOX' => $tile->box(), ...$this->filters, 'limit' => $limit, 'offset' => $offset], $tile);
        $cells = is_array($body['cells'] ?? null) ? array_values($body['cells']) : [];
        $retrievedAt = CarbonImmutable::now();

        $records = [];
        $tileDuplicates = 0;
        foreach ($cells as $cell) {
            $this->report->cellsReturned++;
            $mapped = is_array($cell) ? $this->mapper->map($cell) : ['error' => 'invalid_record', 'message' => 'Not an object.'];
            if (isset($mapped['error'])) {
                $this->report->rejected++;
                $this->report->rejectedByCode[$mapped['error']] = ($this->report->rejectedByCode[$mapped['error']] ?? 0) + 1;

                continue;
            }
            $record = $mapped['record'];
            $identity = RowValidator::identity($record);
            $hash = substr(md5($identity), 0, 10);
            if (isset($seen[$hash])) {
                $tileDuplicates++;
            }
            $seen[$hash] = true;
            if (isset($this->runSeen[$identity])) {
                $this->report->duplicates++;
            }
            $this->runSeen[$identity] = true;
            // The API box lies inside the region box; a polygon region can still exclude part of it.
            if (! $this->region->contains($record['latitude'], $record['longitude'])) {
                $this->report->outOfRegion++;

                continue;
            }
            $records[$identity] = $record;
        }

        $counts = $this->writer->writeApi($records, AcquisitionMethod::AreaApi, $this->region->code, $this->import->id, $retrievedAt);
        $this->report->inserted += $counts['inserted'];
        $this->report->updated += $counts['updated'];
        $this->report->unchanged += $counts['unchanged'];
        $this->report->keptExport += $counts['kept_export'];

        $tile->update([
            'next_offset' => $offset + count($cells),
            'fetched_rows' => $tile->fetched_rows + count($cells),
            'unique_cells' => count($seen),
            'duplicate_rows' => $tile->duplicate_rows + $tileDuplicates,
            'seen_identities' => implode(',', array_keys($seen)),
            'last_fetched_at' => $retrievedAt,
        ]);
        $this->saveProgress();
        ($this->progress)(sprintf('  %s offset %d: %d cells (about %d estimated credits left)', $tile->tile_key, $offset, count($cells), $this->creditsLeft()));

        return $cells;
    }

    /**
     * Sends one request with retries; returns the decoded body or throws TileFailed / StopRun. Every attempt first
     * reserves its worst-case estimated cost and is then settled with its estimate (failed attempts included).
     */
    private function request(string $endpoint, array $query, CellApiTile $tile): array
    {
        $backoff = (array) config('opencellid.api.backoff_seconds');
        $attempts = (int) config('opencellid.api.max_attempts');
        for ($attempt = 1; ; $attempt++) {
            $held = $this->reserve($endpoint, $query, $tile);
            try {
                $result = $this->client->call($endpoint, $query);
            } catch (OpenCellIdException $e) {
                $this->ledger->cancel($held);

                throw new StopRun(false, $e->getMessage());
            }
            $credits = $this->ledger->settle($held, $result);
            $this->report->requests++;
            $this->report->credits += $credits;
            $tile->increment('credits_used', $credits);

            if ($result->ok()) {
                return $result->body;
            }
            $this->report->failedRequests++;
            match (true) {
                $result->outcome === 'daily_limit' => throw new StopRun(true, 'OpenCelliD reported the daily limit (HTTP 429 / code 7). Paused; resume after the cooldown with --resume.'),
                $result->outcome === 'invalid_key' => throw new StopRun(false, 'OpenCelliD rejected the API key (code 2 / HTTP 401). Check OPENCELLID_API_KEY.'),
                $result->outcome === 'invalid_input' => throw new TileFailed((string) $result->message),
                $attempt >= $attempts => throw new TileFailed((string) $result->message),
                default => null,
            };
            Sleep::for((int) ($backoff[$attempt - 1] ?? end($backoff)))->seconds();
        }
    }

    /** Holds the worst case for the next request, or pauses the run. Nothing is sent without a hold. */
    private function reserve(string $endpoint, array $query, CellApiTile $tile): CellApiRequest
    {
        if ($until = $this->ledger->blockedUntil()) {
            throw new StopRun(true, "Paused: the provider reported its daily limit; no requests before {$until->toDateTimeString()} UTC.");
        }
        $worst = $this->ledger->worstCase($endpoint, $query);
        if ($this->report->credits + $worst > $this->runCreditCap) {
            throw new StopRun(true, "Paused: the next request could cost up to {$worst} estimated credits, beyond this run's --max-credits cap. Resume with --resume.");
        }
        try {
            return $this->ledger->reserve($endpoint, $query, $this->import->id, $tile->id);
        } catch (InsufficientCredits $e) {
            $next = $this->ledger->nextCreditAt();
            throw new StopRun(true, "Paused: {$e->getMessage()}".($next ? " Estimated credits start to free up from {$next->toDateTimeString()} UTC." : '').' Resume with --resume.');
        }
    }

    private function creditsLeft(): int
    {
        return max(0, min($this->ledger->remainingEstimate(), $this->runCreditCap - $this->report->credits));
    }

    private function splitTile(CellApiTile $tile, string $reason): void
    {
        $this->grid->split($tile, $this->region, $this->corridor);
        $tile->update(['status' => CellApiTile::SPLIT, 'last_error' => $reason, 'completed_at' => now(), 'seen_identities' => null]);
        $this->report->tilesSplit++;
    }

    private function complete(CellApiTile $tile, string $status, int $unique): void
    {
        $tile->update(['status' => $status, 'unique_cells' => $unique, 'completed_at' => now(), 'seen_identities' => null]);
        if ($status === CellApiTile::COMPLETED) {
            $this->report->tilesCompleted++;
        }
    }

    private function resetGrid(Region $region, string $gridHash): void
    {
        $base = CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash]);
        (clone $base)->whereNotNull('parent_id')->delete();
        (clone $base)->update(['status' => CellApiTile::PENDING, 'expected_count' => null, 'next_offset' => 0, 'fetched_rows' => 0,
            'unique_cells' => 0, 'duplicate_rows' => 0, 'seen_identities' => null, 'failures' => 0, 'last_error' => null, 'completed_at' => null]);
    }

    /** A resumed run continues its counters. */
    private function restoreCounters(): void
    {
        $i = $this->import->refresh();
        $this->report->cellsReturned = $i->total_rows;
        $this->report->inserted = $i->inserted_rows;
        $this->report->updated = $i->updated_rows;
        $this->report->unchanged = $i->unchanged_rows;
        $this->report->duplicates = $i->duplicate_rows;
        $this->report->rejected = $i->rejected_rows;
        $this->report->outOfRegion = $i->out_of_region_rows;
        $this->report->rejectedByCode = $i->rejection_counts ?? [];
        $this->report->requests = $i->api_requests;
        $this->report->credits = 0; // the run cap counts this invocation only
        $this->report->failedRequests = $i->api_failed_requests;
        $this->baseCredits = $i->api_credits;
    }

    private function saveProgress(): void
    {
        $this->import->update([...$this->report->counters(), 'api_credits' => $this->baseCredits + $this->report->credits]);
    }

    private function finish(string $status, ?string $message): void
    {
        $this->saveProgress();
        $this->import->update(['status' => $status, 'error_summary' => $message,
            'completed_at' => $status === CellDatasetImport::COMPLETED ? now() : $this->import->completed_at]);
        $this->report->status = $status;
        $this->report->message = $message;
        $this->report->budgetRemaining = $this->ledger->remainingEstimate();
        if ($this->report->inserted + $this->report->updated > 0) {
            $this->cache->invalidate();
        }
    }

    private function dryRun(Region $region, string $gridHash, array $plan): AreaFetchReport
    {
        $stored = CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash])->whereNull('parent_id')
            ->whereIn('status', [CellApiTile::COMPLETED, CellApiTile::PARTIAL, CellApiTile::SPLIT])->count();
        $this->report->status = 'dry_run';
        $this->report->tilesCompleted = $stored;
        $todo = max(0, count($plan) - $stored);
        $this->report->message = sprintf(
            '%d tiles planned, %d already done: at least %d requests. Credits are estimated per endpoint (getInArea: per cell returned; getInAreaSize: per request), so the total depends on how many cells exist; budget about %d estimated credits per 24 h (limit %d minus reserve %d, to be confirmed on the dashboard). No request was made.',
            count($plan), $stored, $todo, $this->ledger->budget(), $this->ledger->dailyLimit(), $this->ledger->reserveCredits(),
        );

        return $this->report;
    }

    private function gridHash(float $tileKm, ?float $corridorKm): string
    {
        $f = $this->filters;
        ksort($f);

        return substr(hash('sha256', json_encode([$f, round($tileKm, 3), $corridorKm ? round($corridorKm, 3) : null, $this->region->bbox, $this->region->polygon])), 0, 16);
    }
}
