<?php

namespace App\Domain\CellNetwork\Regions;

use InvalidArgumentException;

/** Looks up import regions from config, so no boundary is hard-coded elsewhere. */
class RegionRegistry
{
    public function get(string $code): Region
    {
        $config = config("opencellid.regions.{$code}");
        if (! is_array($config)) {
            throw new InvalidArgumentException("Unknown region [{$code}]. Configured: ".implode(', ', $this->codes()).'.');
        }

        return new Region(
            $code,
            (string) $config['name'],
            array_map('floatval', $config['bbox']),
            $config['polygon'] ?? null,
            $config['places'] ?? [],
        );
    }

    public function default(): Region
    {
        return $this->get((string) config('opencellid.default_region'));
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys(config('opencellid.regions', []));
    }
}
