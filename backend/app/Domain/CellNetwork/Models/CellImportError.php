<?php

namespace App\Domain\CellNetwork\Models;

use Illuminate\Database\Eloquent\Model;

/** A row the import rejected, kept so the export can be checked by hand. */
class CellImportError extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['source_row_number' => 'integer'];
    }
}
