<?php

namespace App\Domain\CellNetwork\Enums;

/**
 * RailVerse's own label for how well a cell position is supported. Not an OpenCelliD score, and never a statement that
 * the cell is on air: thresholds live in config('opencellid.quality'), see docs/opencellid-data-quality.md.
 */
enum CellQuality: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Unknown = 'unknown';

    public static function classify(?int $samples, ?int $rangeM): self
    {
        if ($samples === null || $rangeM === null) {
            return self::Unknown;
        }
        $t = config('opencellid.quality');

        if ($samples < (int) $t['medium_min_samples'] || $rangeM > (int) $t['low_range_m']) {
            return self::Low;
        }
        if ($samples >= (int) $t['high_min_samples'] && $rangeM <= (int) $t['high_max_range_m']) {
            return self::High;
        }

        return self::Medium;
    }
}
