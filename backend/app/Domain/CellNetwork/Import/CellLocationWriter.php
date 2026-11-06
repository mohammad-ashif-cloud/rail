<?php

namespace App\Domain\CellNetwork\Import;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Models\CellLocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes one chunk of validated records. Upserts only, in one transaction per chunk, so a chunk is either fully
 * applied or not at all and re-running an import is harmless. A stored export record is only replaced by one whose
 * source update time is at least as new; an API record (coarser coordinates, no timestamps) is always replaced by an
 * export record. Nothing is ever deleted here.
 */
class CellLocationWriter
{
    protected const COMPARED = ['unit', 'latitude', 'longitude', 'estimated_range_m', 'sample_count', 'changeable',
        'average_signal', 'source_created_at', 'source_updated_at', 'quality'];

    /** Export rows replace any API values: full precision, no API metadata. */
    private const EXPORT_PRECISION = ['acquisition_method' => 'export', 'coordinate_precision' => 'export_as_delivered',
        'coordinate_decimals' => null, 'source_retrieved_at' => null, 'source_metadata' => null];

    /**
     * @param  array<string, array<string, mixed>>  $records  keyed by RowValidator::identity()
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public function write(array $records, string $source, string $regionCode, ?int $importId, bool $dryRun): array
    {
        $existing = $this->existing($records, $source);
        $now = CarbonImmutable::now();
        $rows = [];
        $touch = [];
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];

        foreach ($records as $identity => $record) {
            $current = $existing[$identity] ?? null;
            if ($current === null) {
                $counts['inserted']++;
            } elseif ($this->isOlder($record, $current) || $this->same($record, $current, $regionCode)) {
                $counts['unchanged']++;
                $touch[] = $current->id;

                continue;
            } else {
                $counts['updated']++;
            }
            $rows[] = [
                ...$record,
                'source' => $source,
                'region_code' => $regionCode,
                'last_import_id' => $importId,
                'imported_at' => $now,
                'source_created_at' => $record['source_created_at']?->toDateTimeString(),
                'source_updated_at' => $record['source_updated_at']?->toDateTimeString(),
                ...self::EXPORT_PRECISION,
            ];
        }

        if (! $dryRun && ($rows !== [] || $touch !== [])) {
            DB::transaction(function () use ($rows, $touch, $importId) {
                if ($rows !== []) {
                    CellLocation::query()->upsert(
                        $rows,
                        ['source', 'radio_type', 'mcc', 'mnc', 'area_code', 'cell_id'],
                        [...self::COMPARED, ...array_keys(self::EXPORT_PRECISION), 'region_code', 'last_import_id', 'imported_at', 'updated_at'],
                    );
                }
                // Unchanged records were still present in this snapshot.
                foreach (array_chunk($touch, 1000) as $ids) {
                    CellLocation::query()->whereIn('id', $ids)->update(['last_import_id' => $importId]);
                }
            });
        }

        return $counts;
    }

    /** @return array<string, CellLocation> */
    protected function existing(array $records, string $source): array
    {
        if ($records === []) {
            return [];
        }
        // Superset by cell id, narrowed to exact identities in PHP (portable; no row-value IN needed).
        $found = CellLocation::query()
            ->where('source', $source)
            ->whereIn('cell_id', array_unique(array_column($records, 'cell_id')))
            ->get();
        $byIdentity = [];
        foreach ($found as $location) {
            $identity = "{$location->radio_type->value}|{$location->mcc}|{$location->mnc}|{$location->area_code}|{$location->cell_id}";
            if (isset($records[$identity])) {
                $byIdentity[$identity] = $location;
            }
        }

        return $byIdentity;
    }

    private function isOlder(array $record, CellLocation $current): bool
    {
        // API records rank lower whatever their age (AcquisitionMethod::rank).
        return $current->acquisition_method === AcquisitionMethod::Export
            && $current->source_updated_at !== null
            && ($record['source_updated_at'] === null || $record['source_updated_at']->lt($current->source_updated_at));
    }

    private function same(array $record, CellLocation $current, string $regionCode): bool
    {
        if ($current->region_code !== $regionCode || $current->acquisition_method !== AcquisitionMethod::Export) {
            return false;
        }
        foreach (self::COMPARED as $field) {
            $a = $record[$field];
            $b = $field === 'quality' ? $current->quality->value : $current->{$field};
            if ($a instanceof CarbonImmutable || $b instanceof CarbonImmutable) {
                if ($a?->getTimestamp() !== $b?->getTimestamp()) {
                    return false;
                }
            } elseif (is_float($a) || is_float($b)) {
                if ($a === null || $b === null ? $a !== $b : abs($a - $b) > 1e-7) {
                    return false;
                }
            } elseif ($a !== $b) {
                return false;
            }
        }

        return true;
    }
}
