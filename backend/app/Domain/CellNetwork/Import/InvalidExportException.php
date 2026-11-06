<?php

namespace App\Domain\CellNetwork\Import;

use RuntimeException;

/** The export cannot be imported at all (bad header, missing earlier snapshot, ...). Nothing has been written. */
class InvalidExportException extends RuntimeException {}
