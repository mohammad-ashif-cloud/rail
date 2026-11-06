<?php

namespace Tests\Concerns;

use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Models\CellLocation;
use Carbon\CarbonImmutable;

/**
 * Obviously fake cell data: MNC 99 and cell ids starting with 9, positioned inside the Delhi/NCR pilot box.
 */
trait BuildsCellFixtures
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function cellRow(array $overrides = []): array
    {
        return [
            'radio' => 'LTE', 'mcc' => '404', 'net' => '99', 'area' => '9001', 'cell' => '900001', 'unit' => '7',
            'lon' => '77.2090', 'lat' => '28.6139', 'range' => '1000', 'samples' => '12', 'changeable' => '1',
            'created' => '1700000000', 'updated' => '1760000000', 'averageSignal' => '0',
            ...$overrides,
        ];
    }

    /**
     * Writes rows to a temporary CSV (or .csv.gz) file. `$columns` sets the header order; null rows are skipped.
     *
     * @param  list<array<string, string|null>>  $rows
     */
    protected function exportFile(array $rows, ?array $columns = null, bool $header = true, string $name = 'test-export.csv', bool $gzip = false): string
    {
        $columns ??= array_keys($this->cellRow());
        $lines = $header ? [implode(',', $columns)] : [];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(fn ($c) => $row[$c] ?? '', $columns));
        }
        $dir = sys_get_temp_dir().'/rv-cells-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $path = "{$dir}/{$name}";
        $content = implode("\n", $lines)."\n";
        file_put_contents($path, $gzip ? gzencode($content) : $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    protected function cleanUpExportFiles(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
            @rmdir(dirname($file));
        }
        $this->tempFiles = [];
    }

    protected function makeCell(array $attributes = []): CellLocation
    {
        static $next = 900_000;
        $next++;

        return CellLocation::query()->create([
            'source' => 'opencellid',
            'radio_type' => 'LTE',
            'mcc' => 404,
            'mnc' => 99,
            'area_code' => 9001,
            'cell_id' => $next,
            'unit' => null,
            'latitude' => 28.6139,
            'longitude' => 77.2090,
            'estimated_range_m' => 1000,
            'sample_count' => 12,
            'quality' => CellQuality::High->value,
            'region_code' => 'delhi-ncr',
            'source_updated_at' => CarbonImmutable::parse('2026-10-01 00:00:00', 'UTC'),
            'imported_at' => now(),
            ...$attributes,
        ]);
    }
}
