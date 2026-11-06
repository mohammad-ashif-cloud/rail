<?php

namespace App\Domain\CellNetwork\Api;

use RuntimeException;

/** One tile could not be fetched (invalid input, or transient errors after all retries). The run continues. */
class TileFailed extends RuntimeException {}
