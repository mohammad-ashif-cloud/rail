<?php

namespace App\Domain\Railway\Enums;

enum AlertType: string
{
    case DelayExceeds = 'delay_exceeds';
    case ApproachingStation = 'approaching_station';
    case Cancelled = 'cancelled';
}
