<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Enums\TileStatus;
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
    public function run(Region $region, array $filters, float $tileKm, ?float $corridorKm, ?int $maxCredits, bool $resume, bool $force, bool $dryRun, ?Closure $progress = null, bool $refreshGaps = false): AreaFetchReport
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
        if ($refreshGaps) {
            $this->report->tilesRefreshQueued = $this->queueKnownGaps($region, $gridHash);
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
        $this->report->tilesByStatus = $this->tileCounts($region, $gridHash);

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
                // The whole result fitted in one page; no independent count was requested.
                $this->complete($tile, CellApiTile::UNVERIFIED, count($seen));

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

        // Page until a short page ends the result set, not merely until the count: a count lower than the real result
        // would otherwise hide the rest and look like an exact match. Capped at count + max_paged_count.
        $cap = (int) $tile->expected_count + (int) $cfg['max_paged_count'];
        $ended = false;
        while ($tile->next_offset < $cap) {
            $cells = $this->page($tile, $tile->next_offset, $seen);
            if (count($cells) < $limit) {
                $ended = true;
                break;
            }
        }
        if (! $ended) {
            // Still full pages far beyond the count: a significant excess.
            $note = "Counted {$tile->expected_count} but still receiving full pages at offset {$tile->next_offset}";
            if ($this->grid->canSplit($tile)) {
                $this->splitTile($tile, "{$note}: split.");

                return;
            }
            $this->countExcess($tile, (int) $tile->expected_count, count($seen), "{$note} at the smallest tile size; more records may exist.");

            return;
        }

        $this->classifyCounted($tile, (int) $tile->expected_count, count($seen));
    }

    /**
     * A counted tile, paged to the end: exact → verified; more records than counted → count excess (all kept, never
     * split: a smaller box cannot recover a count that is too low); a shortfall within the tolerance → tolerance gap; a
     * larger shortfall below the split threshold → known gap; otherwise split (or partial at the smallest size).
     */
    private function classifyCounted(CellApiTile $tile, int $expected, int $unique): void
    {
        $cfg = config('opencellid.area_fetch');
        $gap = $expected - $unique;
        $tolerance = max((int) $cfg['count_tolerance_min'], (int) ceil($expected * (float) $cfg['count_tolerance_percent'] / 100));
        if ($gap === 0) {
            $this->complete($tile, CellApiTile::VERIFIED, $unique);
        } elseif ($gap < 0) {
            $this->countExcess($tile, $expected, $unique);
        } elseif ($gap <= $tolerance) {
            $this->recordShortfall($tile, CellApiTile::TOLERANCE_GAP, $expected, $unique);
        } elseif ($gap / $expected * 100 < (float) $cfg['known_gap_max_percent']) {
            // A small shortfall after full paging: splitting would fetch the same cells again. Record it instead.
            $this->knownGap($tile, $expected, $unique);
        } elseif ($this->grid->canSplit($tile)) {
            // A large shortfall: the result set moved while paging; smaller boxes need fewer pages.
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

    private function knownGap(CellApiTile $tile, int $expected, int $unique): void
    {
        $this->recordShortfall($tile, CellApiTile::KNOWN_GAP, $expected, $unique);
    }

    /** Tolerance gap (finished) or known gap (not finished): the shortfall is stored either way. */
    private function recordShortfall(CellApiTile $tile, string $status, int $expected, int $unique): void
    {
        $gap = $expected - $unique;
        $percent = round($gap / $expected * 100, 2);
        $known = $status === CellApiTile::KNOWN_GAP;
        $tile->update([
            'status' => $status,
            'unique_cells' => $unique,
            'gap_cells' => $gap,
            'gap_percent' => $percent,
            'gap_recorded_at' => $tile->last_fetched_at ?? now(),
            'completed_at' => $known ? null : now(),
            'seen_identities' => null,
            'last_error' => $known
                ? "Known gap: counted {$expected}, received {$unique} unique cells ({$percent}%). Not verified complete."
                : "Within tolerance: counted {$expected}, received {$unique} unique cells ({$percent}% short). Not an exact match.",
        ]);
        if ($known) {
            $this->report->tilesKnownGap++;
            $this->report->knownGapCells += $gap;
        } else {
            $this->report->tilesToleranceGap++;
            $this->report->toleranceGapCells += $gap;
        }
    }

    /** More unique records than the count said: every record is kept and the excess recorded. */
    private function countExcess(CellApiTile $tile, int $expected, int $unique, ?string $note = null): void
    {
        $excess = $unique - $expected;
        $percent = $expected > 0 ? round($excess / $expected * 100, 2) : 100.0;
        $tile->update([
            'status' => CellApiTile::COUNT_EXCESS,
            'unique_cells' => $unique,
            'excess_cells' => $excess,
            'excess_percent' => min($percent, 999.99),
            'gap_recorded_at' => $tile->last_fetched_at ?? now(),
            'completed_at' => now(),
            'seen_identities' => null,
            'last_error' => "Count excess: counted {$expected}, received {$unique} unique cells ({$excess} more, {$percent}%). Not an exact match."
                .($percent >= (float) config('opencellid.area_fetch.known_gap_max_percent') ? ' Significant.' : '')
                .($note ? " {$note}" : ''),
        ]);
        $this->report->tilesCountExcess++;
        $this->report->countExcessCells += $excess;
    }

    /** --refresh-gaps: known-gap tiles of this grid are fetched again from the start. @return int tiles queued */
    private function queueKnownGaps(Region $region, string $gridHash): int
    {
        return CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash, 'status' => CellApiTile::KNOWN_GAP])
            ->update(['status' => CellApiTile::PENDING, 'expected_count' => null, 'next_offset' => 0, 'fetched_rows' => 0,
                'unique_cells' => 0, 'duplicate_rows' => 0, 'seen_identities' => null]);
    }

    /** @return array<string, int> */
    private function tileCounts(Region $region, string $gridHash): array
    {
        return CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash])
            ->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->toBase()->pluck('aggregate', 'status')
            ->map(fn ($n) => (int) $n)->sortKeys()->all();
    }

    private function complete(CellApiTile $tile, string $status, int $unique): void
    {
        $tile->update(['status' => $status, 'unique_cells' => $unique, 'completed_at' => now(), 'seen_identities' => null]);
        match ($status) {
            CellApiTile::VERIFIED => $this->report->tilesVerified++,
            CellApiTile::UNVERIFIED => $this->report->tilesUnverified++,
            default => null,
        };
    }

    private function resetGrid(Region $region, string $gridHash): void
    {
        $base = CellApiTile::query()->where(['region_code' => $region->code, 'grid_hash' => $gridHash]);
        (clone $base)->whereNotNull('parent_id')->delete();
        (clone $base)->update(['status' => CellApiTile::PENDING, 'expected_count' => null, 'next_offset' => 0, 'fetched_rows' => 0,
            'unique_cells' => 0, 'duplicate_rows' => 0, 'seen_identities' => null, 'failures' => 0, 'last_error' => null, 'completed_at' => null,
            'gap_cells' => null, 'gap_percent' => null, 'gap_recorded_at' => null, 'excess_cells' => null, 'excess_percent' => null]);
    }

    /** A resumed run starts from its saved totals; the report's own counters cover this invocation only. */
    private function restoreCounters(): void
    {
        $i = $this->import->refresh();
        $this->report->runBase = [
            'requests' => (int) $i->api_requests,
            'credits' => (int) $i->api_credits,
            'failed_requests' => (int) $i->api_failed_requests,
            'cells_returned' => (int) $i->total_rows,
            'inserted' => (int) $i->inserted_rows,
            'updated' => (int) $i->updated_rows,
            'unchanged' => (int) $i->unchanged_rows,
            'kept_export' => 0,
            'duplicates' => (int) $i->duplicate_rows,
            'rejected' => (int) $i->rejected_rows,
            'out_of_region' => (int) $i->out_of_region_rows,
        ];
        $this->report->runBaseRejectedByCode = $i->rejection_counts ?? [];
    }

    private function saveProgress(): void
    {
        $this->import->update($this->report->counters());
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
            ->whereIn('status', TileStatus::terminalValues())->count();
        $this->report->status = 'dry_run';
        $this->report->tilesTerminal = $stored;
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
