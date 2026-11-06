<?php

namespace App\Domain\CellNetwork\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One HTTP request to the OpenCelliD API: what was sent (never the key), the answer, the budget held before sending
 * and the ESTIMATED credits afterwards. Confirmed credits come only from dashboard reconciliations.
 */
class CellApiRequest extends Model
{
    public const RESERVED = 'reserved';

    public const SETTLED = 'settled';

    public const CANCELLED = 'cancelled';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'http_status' => 'integer',
            'app_error_code' => 'integer',
            'result_count' => 'integer',
            'reserved_credits' => 'integer',
            'estimated_credits' => 'integer',
            'provider_credits' => 'integer',
            'duration_ms' => 'integer',
            'requested_at' => 'immutable_datetime',
        ];
    }
}
