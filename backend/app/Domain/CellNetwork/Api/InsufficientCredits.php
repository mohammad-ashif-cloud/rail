<?php

namespace App\Domain\CellNetwork\Api;

use RuntimeException;

/** The estimated remaining budget cannot cover a request's worst case; nothing was sent. */
class InsufficientCredits extends RuntimeException
{
    public function __construct(public readonly int $needed, public readonly int $remaining)
    {
        parent::__construct("A request needs up to {$needed} credits but about {$remaining} are estimated to remain in the budget.");
    }
}
