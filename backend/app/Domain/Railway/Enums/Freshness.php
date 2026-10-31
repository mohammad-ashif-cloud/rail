<?php

namespace App\Domain\Railway\Enums;

enum Freshness: string
{
    case Fresh = 'fresh';
    case Stale = 'stale';
    case Expired = 'expired';
    /** Timetable-derived data has no observation time. */
    case NotApplicable = 'not_applicable';
    case Unknown = 'unknown';
}
