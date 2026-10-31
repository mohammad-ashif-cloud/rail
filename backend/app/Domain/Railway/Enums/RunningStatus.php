<?php

namespace App\Domain\Railway\Enums;

enum RunningStatus: string
{
    case NotStarted = 'not_started';
    case Running = 'running';
    case AtStation = 'at_station';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Unknown = 'unknown';
}
