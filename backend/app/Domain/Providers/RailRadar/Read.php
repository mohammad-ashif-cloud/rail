<?php

namespace App\Domain\Providers\RailRadar;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Defensive readers for provider payloads: each returns null for a missing or malformed value instead of
 * guessing, so nothing questionable reaches our API.
 */
final class Read
{
    public static function str(mixed $v, int $max = 200): ?string
    {
        return is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
    }

    public static function int(mixed $v, ?int $min = null, ?int $max = null): ?int
    {
        if (! is_numeric($v)) {
            return null;
        }
        $i = (int) round((float) $v);

        return ($min !== null && $i < $min) || ($max !== null && $i > $max) ? null : $i;
    }

    public static function float(mixed $v, ?float $min = null, ?float $max = null): ?float
    {
        if (! is_numeric($v)) {
            return null;
        }
        $f = (float) $v;

        return ($min !== null && $f < $min) || ($max !== null && $f > $max) ? null : $f;
    }

    public static function bool(mixed $v): ?bool
    {
        return is_bool($v) ? $v : null;
    }

    /** Station code (letters/digits, up to 8). */
    public static function code(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Z0-9]{1,8}$/', strtoupper(trim($v))) ? strtoupper(trim($v)) : null;
    }

    /** Train number (4–6 alphanumerics). */
    public static function train(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9A-Za-z]{4,6}$/', trim($v)) ? strtoupper(trim($v)) : null;
    }

    /** "HH:MM" clock time. */
    public static function clock(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : null;
    }

    public static function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    /** ISO 8601 instant, returned in railway local time (IST) for display. */
    public static function instant(mixed $v): ?string
    {
        if (! is_string($v) || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($v)->setTimezone(config('railverse.timezone', 'Asia/Kolkata'))->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<string> lowercase three-letter day codes, in week order */
    public static function runDays(mixed $v): ?array
    {
        if (! is_array($v)) {
            return null;
        }
        $days = array_values(array_intersect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], array_map(fn ($d) => is_string($d) ? strtolower($d) : '', $v)));

        return $days;
    }

    /** @return array{code: string, name: ?string}|null */
    public static function station(mixed $v): ?array
    {
        if (! is_array($v) || ($code = self::code($v['code'] ?? null)) === null) {
            return null;
        }

        return ['code' => $code, 'name' => self::str($v['name'] ?? null)];
    }

    /** @return list<array<string, mixed>> */
    public static function list(mixed $v): array
    {
        return is_array($v) && array_is_list($v) ? array_values(array_filter($v, 'is_array')) : [];
    }
}
