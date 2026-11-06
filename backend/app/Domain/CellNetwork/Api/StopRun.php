<?php

namespace App\Domain\CellNetwork\Api;

use RuntimeException;

/** Ends a fetch-area run early. `pause` = resumable later (budget, rate limit); otherwise the run failed. */
class StopRun extends RuntimeException
{
    public function __construct(public readonly bool $pause, string $message)
    {
        parent::__construct($message);
    }
}
