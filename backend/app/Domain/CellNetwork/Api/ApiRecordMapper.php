<?php

namespace App\Domain\CellNetwork\Api;

use App\Domain\CellNetwork\Import\RowValidator;

/**
 * Maps one API cell object onto the export field names and validates it with the same rules as the country export.
 * API names (verified against the docs and a live response, 2026-11-06): lat, lon, mcc, mnc, lac, cellid,
 * averageSignalStrength, range, samples, changeable, radio, rnc, cid, tac, sid, nid, bid. `lac` is the area code for
 * every technology (the glossary: TAC "in cell lookups, pass it as lac"); `cellid` is the export's `cell`.
 * No created/updated times and no `unit` (PSC/PCI) are returned, so those stay empty.
 */
class ApiRecordMapper
{
    /** Kept as returned in source_metadata: no column of their own, meaning not defined by the docs. */
    private const METADATA_FIELDS = ['rnc', 'cid', 'tac', 'sid', 'nid', 'bid'];

    public function __construct(private readonly RowValidator $validator) {}

    /** @return array{record: array<string, mixed>}|array{error: string, message: string} */
    public function map(array $cell): array
    {
        $str = fn ($v) => $v === null || $v === '' ? null : (is_float($v) ? rtrim(rtrim(sprintf('%.8F', $v), '0'), '.') : (string) $v);

        $result = $this->validator->validate([
            'radio' => $str($cell['radio'] ?? null),
            'mcc' => $str($cell['mcc'] ?? null),
            'net' => $str($cell['mnc'] ?? null),
            'area' => $str($cell['lac'] ?? null),
            'cell' => $str($cell['cellid'] ?? null),
            'unit' => null,
            'lat' => $str($cell['lat'] ?? null),
            'lon' => $str($cell['lon'] ?? null),
            'range' => $str($cell['range'] ?? null),
            'samples' => $str($cell['samples'] ?? null),
            'changeable' => $str($cell['changeable'] ?? null),
            'averageSignal' => $str($cell['averageSignalStrength'] ?? null),
            'created' => null,
            'updated' => null,
        ]);
        if (isset($result['record'])) {
            $result['record']['source_metadata'] = array_intersect_key($cell, array_flip(self::METADATA_FIELDS)) ?: null;
        }

        return $result;
    }
}
