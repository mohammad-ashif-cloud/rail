<?php

namespace App\Domain\CellNetwork\Enums;

/**
 * How a cell record was obtained. Precedence: a record is only replaced by one of the same or higher rank
 * (docs/opencellid-api-acquisition.md "Update precedence").
 */
enum AcquisitionMethod: string
{
    /** Country or full CSV export: coordinates as delivered, with created/updated times. */
    case Export = 'export';

    /** cell/getInArea: coordinates rounded by the API (2 decimals for MCC 404-406), no timestamps. */
    case AreaApi = 'area_api';

    /** cell/get: same rounding as area results for India, no timestamps. */
    case CellApi = 'cell_api';

    public function rank(): int
    {
        return match ($this) {
            self::Export => 2,
            self::AreaApi, self::CellApi => 1,
        };
    }

    /**
     * Decimals the API documents for this MCC (cell/get: up to 4, getInArea: up to 3; 2 for MCC 404-406).
     * Null for exports, whose precision is as delivered.
     */
    public function documentedDecimals(int $mcc): ?int
    {
        if ($this === self::Export) {
            return null;
        }
        if ($mcc >= 404 && $mcc <= 406) {
            return 2;
        }

        return $this === self::CellApi ? 4 : 3;
    }

    public function precisionClass(int $mcc): string
    {
        return match (true) {
            $this === self::Export => 'export_as_delivered',
            $this->documentedDecimals($mcc) <= 2 => 'coarse_api_estimate',
            default => 'api_rounded',
        };
    }
}
