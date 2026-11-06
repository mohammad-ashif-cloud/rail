<?php

namespace App\Domain\CellNetwork\Services;

/**
 * Operator names for MCC/MNC pairs, only from entries in config('opencellid.operators') that cite a reference.
 * No name is ever derived or guessed: without a verified entry the caller shows MCC/MNC.
 */
class OperatorDirectory
{
    /** @return array{name: string, reference: string}|null */
    public function lookup(int $mcc, int $mnc): ?array
    {
        $entry = config('opencellid.operators')["{$mcc}-{$mnc}"] ?? null;
        if (! is_array($entry) || trim((string) ($entry['name'] ?? '')) === '' || trim((string) ($entry['reference'] ?? '')) === '') {
            return null;
        }

        return ['name' => (string) $entry['name'], 'reference' => (string) $entry['reference']];
    }
}
