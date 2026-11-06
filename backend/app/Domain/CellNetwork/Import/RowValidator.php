<?php

namespace App\Domain\CellNetwork\Import;

use App\Domain\CellNetwork\Enums\CellQuality;
use App\Domain\CellNetwork\Enums\RadioType;
use Carbon\CarbonImmutable;

/**
 * Turns one export row into a `cell_locations` record, or says why it cannot be used. Nothing is guessed: a missing
 * optional field stays null, and a value outside its documented range rejects the row.
 */
class RowValidator
{
    /** 2000-01-01: no earlier timestamp is plausible for this database. */
    private const MIN_TIMESTAMP = 946_684_800;

    /**
     * @param  array<string, ?string>  $v
     * @return array{record: array<string, mixed>}|array{error: string, message: string}
     */
    public function validate(array $v): array
    {
        $radio = RadioType::normalize($v['radio'] ?? null);
        if ($radio === null) {
            return $this->reject('invalid_radio', 'Unknown radio type "'.($v['radio'] ?? '').'".');
        }

        // ITU E.212: geographic MCCs are 200-799.
        $mcc = $this->int($v['mcc'] ?? null);
        if ($mcc === null || $mcc < 200 || $mcc > 799) {
            return $this->reject('invalid_mcc', 'MCC must be an integer between 200 and 799.');
        }
        // MNC is up to 3 digits; a CDMA SID is up to 15 bits.
        $mnc = $this->int($v['net'] ?? null);
        if ($mnc === null || $mnc > ($radio === RadioType::Cdma ? 32_767 : 999)) {
            return $this->reject('invalid_mnc', 'Network code (net) is missing or out of range.');
        }
        $area = $this->int($v['area'] ?? null);
        if ($area === null || $area > $radio->maxArea()) {
            return $this->reject('invalid_area', "Area code is missing or above {$radio->maxArea()} for {$radio->value}.");
        }
        $cell = $this->int($v['cell'] ?? null);
        if ($cell === null || $cell > $radio->maxCell()) {
            return $this->reject('invalid_cell', "Cell ID is missing or above {$radio->maxCell()} for {$radio->value}.");
        }
        $unit = $this->int($v['unit'] ?? null);
        if (($v['unit'] ?? null) !== null && ($unit === null || $unit > 65_535)) {
            return $this->reject('invalid_unit', 'Unit must be a non-negative integer.');
        }

        $lat = $this->float($v['lat'] ?? null);
        $lng = $this->float($v['lon'] ?? null);
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return $this->reject('invalid_coordinates', 'Latitude/longitude are missing, out of range or 0,0.');
        }

        $optional = [];
        foreach (['range' => 4_294_967_295, 'samples' => 4_294_967_295, 'changeable' => 1] as $field => $max) {
            $optional[$field] = $this->int($v[$field] ?? null);
            if (($v[$field] ?? null) !== null && ($optional[$field] === null || $optional[$field] > $max)) {
                return $this->reject('invalid_number', ucfirst($field).' must be a non-negative integer.');
            }
        }
        $signal = $this->int($v['averageSignal'] ?? null, signed: true);
        if (($v['averageSignal'] ?? null) !== null && ($signal === null || abs($signal) > 32_767)) {
            return $this->reject('invalid_number', 'averageSignal must be an integer.');
        }

        $times = [];
        foreach (['created', 'updated'] as $field) {
            $ts = $this->int($v[$field] ?? null);
            if (($v[$field] ?? null) !== null && ($ts === null || $ts < self::MIN_TIMESTAMP || $ts > CarbonImmutable::now()->addDay()->getTimestamp())) {
                return $this->reject('invalid_timestamp', ucfirst($field).' is not a plausible Unix timestamp.');
            }
            $times[$field] = $ts === null ? null : CarbonImmutable::createFromTimestampUTC($ts);
        }

        return ['record' => [
            'radio_type' => $radio->value,
            'mcc' => $mcc,
            'mnc' => $mnc,
            'area_code' => $area,
            'cell_id' => $cell,
            'unit' => $unit,
            'latitude' => round($lat, 6),
            'longitude' => round($lng, 6),
            'estimated_range_m' => $optional['range'],
            'sample_count' => $optional['samples'],
            'changeable' => $optional['changeable'],
            // Documented as deprecated and always 0: a 0 is not a measurement, so it is not stored as one.
            'average_signal' => $signal === 0 ? null : $signal,
            'source_created_at' => $times['created'],
            'source_updated_at' => $times['updated'],
            'quality' => CellQuality::classify($optional['samples'], $optional['range'])->value,
        ]];
    }

    public static function identity(array $record): string
    {
        return "{$record['radio_type']}|{$record['mcc']}|{$record['mnc']}|{$record['area_code']}|{$record['cell_id']}";
    }

    private function reject(string $code, string $message): array
    {
        return ['error' => $code, 'message' => $message];
    }

    private function int(?string $value, bool $signed = false): ?int
    {
        if ($value === null || ! preg_match($signed ? '/^-?\d{1,18}$/' : '/^\d{1,18}$/', $value)) {
            return null;
        }

        return (int) $value;
    }

    private function float(?string $value): ?float
    {
        return $value !== null && is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
