<?php

namespace App\Domain\CellNetwork\Api;

use RuntimeException;

/** An OpenCelliD API call was not made or failed. `reason` is a stable code; messages never contain the API key. */
class OpenCellIdException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
