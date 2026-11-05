<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\Services\DisruptionService;
use App\Http\Controllers\Api\V1\Concerns\RespondsWithProviderData;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Active cancellations, diversions and reschedules across the network. */
class DisruptionController extends Controller
{
    use RespondsWithProviderData;

    public function __construct(private readonly DisruptionService $disruptions) {}

    public function index(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => ['nullable', 'string', 'in:'.implode(',', DisruptionService::TYPES)]])['type'] ?? 'all';

        return $this->provider($this->disruptions->list($type), 120);
    }

    public function summary(): JsonResponse
    {
        return $this->provider($this->disruptions->summary(), 120);
    }
}
