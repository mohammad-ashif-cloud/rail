<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Import\CellLocationWriter;
use App\Domain\CellNetwork\Models\CellLocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes cells returned by the API. Update precedence (docs/opencellid-api-acquisition.md):
 *
 * 1. Never replaces an export record (higher rank: full-precision coordinates and source timestamps).
 * 2. Replaces an API record (area or single lookup, same rank) when the newer answer differs; otherwise only the
 *    retrieval time is refreshed.
 * 3. An export import later replaces API records (CellLocationWriter).
 */
class ApiCellWriter extends CellLocationWriter
{
    private const API_COMPARED = ['latitude', 'longitude', 'estimated_range_m', 'sample_count', 'changeable', 'average_signal', 'quality', 'source_metadata'];

    /**
     * @param  array<string, array<string, mixed>>  $records  keyed by RowValidator::identity(), RowValidator records plus source_metadata
     * @return array{inserted: int, updated: int, unchanged: int, kept_export: int}
     */
    public function writeApi(array $records, AcquisitionMethod $method, string $regionCode, ?int $importId, CarbonImmutable $retrievedAt, bool $dryRun = false): array
    {
        $source = (string) config('opencellid.source');
        $existing = $this->existing($records, $source);
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'kept_export' => 0];
        $rows = [];
        $touch = [];

        foreach ($records as $identity => $record) {
            $current = $existing[$identity] ?? null;
            if ($current !== null && $current->acquisition_method->rank() > $method->rank()) {
                $counts['kept_export']++;

                continue;
            }
            if ($current !== null && $this->sameApi($record, $current)) {
                $counts['unchanged']++;
                $touch[] = $current->id;

                continue;
            }
            $counts[$current === null ? 'inserted' : 'updated']++;
            $rows[] = [
                ...$record,
                'source' => $source,
                'acquisition_method' => $method->value,
                'coordinate_precision' => $method->precisionClass($record['mcc']),
                'coordinate_decimals' => $method->documentedDecimals($record['mcc']),
                // The API returns no created/updated times: never invented.
                'source_created_at' => null,
                'source_updated_at' => null,
                'source_retrieved_at' => $retrievedAt,
                'source_metadata' => json_encode($record['source_metadata']),
                'region_code' => $regionCode,
                'last_import_id' => $importId,
                'imported_at' => $retrievedAt,
            ];
        }

        if (! $dryRun && ($rows !== [] || $touch !== [])) {
            DB::transaction(function () use ($rows, $touch, $importId, $retrievedAt) {
                if ($rows !== []) {
                    CellLocation::query()->upsert(
                        $rows,
                        ['source', 'radio_type', 'mcc', 'mnc', 'area_code', 'cell_id'],
                        [...self::COMPARED, 'acquisition_method', 'coordinate_precision', 'coordinate_decimals', 'source_retrieved_at',
                            'source_metadata', 'region_code', 'last_import_id', 'imported_at', 'updated_at'],
                    );
                }
                foreach (array_chunk($touch, 1000) as $ids) {
                    CellLocation::query()->whereIn('id', $ids)->update(['last_import_id' => $importId, 'source_retrieved_at' => $retrievedAt]);
                }
            });
        }

        return $counts;
    }

    private function sameApi(array $record, CellLocation $current): bool
    {
        foreach (self::API_COMPARED as $field) {
            $a = $record[$field];
            $b = match ($field) {
                'quality' => $current->quality->value,
                default => $current->{$field},
            };
            if (is_float($a) || is_float($b)) {
                if ($a === null || $b === null ? $a !== $b : abs($a - $b) > 1e-7) {
                    return false;
                }
            } elseif ($a != $b) {
                return false;
            }
        }

        return true;
    }
}
