<?php

namespace App\Domain\CellNetwork\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit trail of a stored value corrected after the fact: what it was, what it became, and why. */
class CellDataCorrection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['applied_at' => 'immutable_datetime'];
    }

    public static function log(string $table, int $id, string $field, mixed $old, mixed $new, string $reason): self
    {
        return static::query()->create([
            'subject_table' => $table,
            'subject_id' => $id,
            'field' => $field,
            'old_value' => is_scalar($old) || $old === null ? $old : json_encode($old),
            'new_value' => is_scalar($new) || $new === null ? $new : json_encode($new),
            'reason' => mb_substr($reason, 0, 500),
            'applied_at' => now(),
        ]);
    }
}
