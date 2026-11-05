<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Passengers\Services\PnrService;
use App\Http\Controllers\Api\V1\Concerns\RespondsWithProviderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PnrRequest;
use Illuminate\Http\JsonResponse;

/**
 * PNR status and confirmation prediction. POST so the PNR stays out of URLs and access logs;
 * answers are never cached (Cache-Control: no-store).
 */
class PnrController extends Controller
{
    use RespondsWithProviderData;

    public function __construct(private readonly PnrService $pnr) {}

    public function status(PnrRequest $request): JsonResponse
    {
        return $this->provider($this->pnr->status($request->validated('pnr')), 0);
    }

    public function prediction(PnrRequest $request): JsonResponse
    {
        return $this->provider($this->pnr->prediction($request->validated('pnr')), 0);
    }
}
