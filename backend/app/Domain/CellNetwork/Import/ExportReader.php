<?php

namespace App\Domain\CellNetwork\Import;

use Generator;
use RuntimeException;

/**
 * Streams an OpenCelliD export (cell_towers.csv, a country file or a cell_towers_diff-*.csv.gz) one row at a time,
 * so a country export never has to fit in memory. Gzip files are read without unpacking them first.
 *
 * Columns are matched by header name. The docs do not say whether files carry a header row, so a file without one
 * is refused unless the caller passes `headerless`, which applies the documented column order
 * (https://wiki.opencellid.org/docs/downloads/database-format, checked 2026-11-06).
 */
class ExportReader
{
    /** Documented column order, used only for headerless files. */
    public const DOCUMENTED_COLUMNS = ['radio', 'mcc', 'net', 'area', 'cell', 'unit', 'lon', 'lat', 'range', 'samples',
        'changeable', 'created', 'updated', 'averageSignal'];

    public const REQUIRED_COLUMNS = ['radio', 'mcc', 'net', 'area', 'cell', 'lon', 'lat'];

    /** @var array<string, int> column name → index */
    private array $columns = [];

    public function __construct(private readonly string $path, private readonly bool $headerless = false) {}

    /**
     * @return Generator<int, array{line: int, values: array<string, ?string>, raw: list<?string>}|array{line: int, error: string, raw: list<?string>}>
     */
    public function rows(): Generator
    {
        $handle = $this->open();
        try {
            $line = 0;
            if ($this->headerless) {
                $this->columns = array_flip(self::DOCUMENTED_COLUMNS);
            } else {
                $header = fgetcsv($handle, escape: '');
                $line++;
                $this->columns = $this->parseHeader($header === false ? [] : $header);
            }
            $width = count($this->columns) === 0 ? 0 : max($this->columns) + 1;

            while (($raw = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                // fgetcsv returns [null] for a blank line.
                if ($raw === [null]) {
                    continue;
                }
                if (count($raw) < $width) {
                    yield ['line' => $line, 'error' => sprintf('Expected at least %d columns, found %d.', $width, count($raw)), 'raw' => $raw];

                    continue;
                }
                $values = [];
                foreach ($this->columns as $name => $index) {
                    $value = trim((string) $raw[$index]);
                    $values[$name] = $value === '' ? null : $value;
                }
                yield ['line' => $line, 'values' => $values, 'raw' => $raw];
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return resource */
    private function open()
    {
        if (! is_file($this->path) || ! is_readable($this->path)) {
            throw new RuntimeException("Export file not found or not readable: {$this->path}");
        }
        $probe = fopen($this->path, 'rb');
        $magic = fread($probe, 2);
        fclose($probe);
        $handle = fopen(($magic === "\x1f\x8b" ? 'compress.zlib://' : '').$this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Could not open export file: {$this->path}");
        }

        return $handle;
    }

    /** @return array<string, int> */
    private function parseHeader(array $header): array
    {
        $known = array_combine(array_map('strtolower', self::DOCUMENTED_COLUMNS), self::DOCUMENTED_COLUMNS);
        $columns = [];
        foreach ($header as $index => $name) {
            $name = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $name)));
            // Unknown extra columns are ignored; a repeated column keeps its first position.
            if (isset($known[$name]) && ! isset($columns[$known[$name]])) {
                $columns[$known[$name]] = $index;
            }
        }
        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($columns)));
        if ($missing !== []) {
            $looksLikeData = isset($header[0]) && preg_match('/^(GSM|UMTS|LTE|NR|NBIOT|CDMA)$/i', trim((string) $header[0]));
            throw new InvalidExportException(
                'Missing required columns: '.implode(', ', $missing).'.'
                .($looksLikeData ? ' The first line looks like data, not a header: if this export has no header row, pass --headerless to use the documented column order.' : ''),
            );
        }

        return $columns;
    }
}
