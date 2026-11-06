<?php

namespace App\Domain\CellNetwork\Enums;

/**
 * Radio technologies named in the OpenCelliD database format and API docs. Which of them occur in a region depends
 * on the export; nothing assumes all are present.
 */
enum RadioType: string
{
    case Gsm = 'GSM';
    case Umts = 'UMTS';
    case Lte = 'LTE';
    case Nr = 'NR';
    case NbIot = 'NBIOT';
    case Cdma = 'CDMA';

    /** Exact spellings only, ignoring case; WCDMA is the air interface of UMTS. */
    public static function normalize(?string $value): ?self
    {
        $value = strtoupper(trim((string) $value));

        return $value === 'WCDMA' ? self::Umts : self::tryFrom($value);
    }

    /** Upper bound of the export's `area` column for this technology. */
    public function maxArea(): int
    {
        return match ($this) {
            // NR TAC is 24 bits; LAC/TAC/NID are 16 bits.
            self::Nr => 16_777_215,
            default => 65_535,
        };
    }

    /** Upper bound of the export's `cell` column for this technology. */
    public function maxCell(): int
    {
        return match ($this) {
            self::Gsm, self::Cdma => 65_535,
            // UTRAN cell id (RNC + CID) and E-UTRAN cell id: 28 bits.
            self::Umts, self::Lte, self::NbIot => 268_435_455,
            // NR cell identity: 36 bits.
            self::Nr => 68_719_476_735,
        };
    }

    /** What the export's `area` column means for this technology. */
    public function areaLabel(): string
    {
        return match ($this) {
            self::Gsm, self::Umts => 'LAC',
            self::Lte, self::Nr, self::NbIot => 'TAC',
            self::Cdma => 'NID',
        };
    }

    /** What the export's `unit` column means for this technology, or null when the docs leave it empty. */
    public function unitLabel(): ?string
    {
        return match ($this) {
            self::Umts => 'PSC',
            self::Lte => 'PCI',
            default => null,
        };
    }
}
