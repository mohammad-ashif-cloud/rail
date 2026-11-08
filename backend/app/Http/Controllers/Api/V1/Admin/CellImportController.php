<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\CellNetwork\Api\ApiUsageReport;
use App\Domain\CellNetwork\Api\CreditReconciler;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Domain\CellNetwork\Models\CellImportError;
use App\Domain\CellNetwork\Services\CellDataQualityService;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Import history for administrators. Imports themselves run from the command line
 * (`railverse:opencellid:import`); this is read-only.
 */
class CellImportController extends Controller
{
    public function index(CellDataQualityService $quality): JsonResponse
    {
        $imports = CellDatasetImport::query()->latest('id')->limit(50)->get();

        return response()->json([
            'data' => $imports->map(fn (CellDatasetImport $i) => [
                ...$quality->importSummary($i),
                'source' => $i->source,
                'acquisition_method' => $i->acquisition_method,
                'filters' => $i->filters,
                'api_requests' => $i->api_requests,
                'api_credits' => $i->api_credits,
                'api_failed_requests' => $i->api_failed_requests,
                'region_code' => $i->region_code,
                'original_filename' => $i->original_filename,
                'stored_path' => $i->stored_path,
                'file_checksum' => $i->file_checksum,
                'file_size_bytes' => $i->file_size_bytes,
                'started_at' => $i->started_at?->toIso8601ZuluString(),
                'error_summary' => $i->error_summary,
            ])->all(),
            'meta' => ['last_successful_import_id' => $imports->firstWhere('status', CellDatasetImport::COMPLETED)?->id],
        ])->header('Cache-Control', 'no-store');
    }

    /** API request budget, tile progress and API-collected cell totals (docs/opencellid-api-acquisition.md). */
    public function apiUsage(Request $request, ApiUsageReport $usage): JsonResponse
    {
        $region = $request->validate(['region' => ['nullable', 'string', Rule::in(array_keys(config('opencellid.regions')))]])['region'] ?? null;

        return response()->json(['data' => $usage->report($region)])->header('Cache-Control', 'no-store');
    }

    /** Dashboard reconciliations, newest first, with the per-endpoint comparison. */
    public function reconciliations(CreditReconciler $reconciler): JsonResponse
    {
        $entries = CellApiUsageReconciliation::query()->latest('recorded_at')->latest('id')->limit(30)->get();

        return response()->json(['data' => $entries->map(fn ($r) => $this->reconciliation($r, $reconciler))->all()])->header('Cache-Control', 'no-store');
    }

    /**
     * Records usage totals copied from the OpenCelliD dashboard. Admin only; no API request is made. Body:
     * {"usage_date": "2026-11-06", "endpoints": [{"endpoint": "getInArea", "requests": 12, "credits": 288}], "daily_limit": 5000, "note": "..."}
     */
    public function storeReconciliation(Request $request, CreditReconciler $reconciler): JsonResponse
    {
        $data = $request->validate([
            'usage_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:'.now('UTC')->toDateString()],
            'endpoints' => ['required', 'array', 'min:1', 'max:3'],
            'endpoints.*.endpoint' => ['required', 'string', Rule::in(['getInArea', 'getInAreaSize', 'get'])],
            'endpoints.*.requests' => ['required', 'integer', 'min:0', 'max:10000000'],
            'endpoints.*.credits' => ['required', 'integer', 'min:0', 'max:100000000'],
            'daily_limit' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:500'],
            // Replace an earlier entry for the same day explicitly; it stays, marked superseded.
            'corrects_id' => ['nullable', 'integer', 'exists:cell_api_usage_reconciliations,id'],
            'correction_reason' => ['nullable', 'required_with:corrects_id', 'string', 'min:5', 'max:500'],
        ]);
        $endpoints = [];
        foreach ($data['endpoints'] as $e) {
            $endpoints[CreditReconciler::endpoint($e['endpoint'])] = ['requests' => (int) $e['requests'], 'credits' => (int) $e['credits']];
        }
        try {
            $entry = $reconciler->record(CarbonImmutable::createFromFormat('!Y-m-d', $data['usage_date'], 'UTC'), $endpoints,
                $data['daily_limit'] ?? null, $data['note'] ?? null, $request->user()->id, $data['corrects_id'] ?? null, $data['correction_reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['corrects_id' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->reconciliation($entry, $reconciler)], 201);
    }

    private function reconciliation(CellApiUsageReconciliation $r, CreditReconciler $reconciler): array
    {
        return [
            'id' => $r->id,
            'usage_date' => $r->usage_date->toDateString(),
            'recorded_at' => $r->recorded_at->toIso8601ZuluString(),
            'dashboard_requests' => $r->dashboard_requests,
            'dashboard_credits' => $r->dashboard_credits,
            'dashboard_daily_limit' => $r->dashboard_daily_limit,
            'local_requests' => $r->local_requests,
            'local_estimated_credits' => $r->local_estimated_credits,
            'endpoints' => $reconciler->compare($r),
            'excess_credits' => $r->excessCredits(),
            'corrects_id' => $r->corrects_id,
            'correction_reason' => $r->correction_reason,
            'superseded_by' => $r->superseded_by,
            'note' => $r->note,
        ];
    }

    public function errors(int $id): JsonResponse
    {
        $import = CellDatasetImport::query()->findOrFail($id);
        $errors = CellImportError::query()->where('import_id', $import->id)->orderBy('source_row_number')->paginate(100);

        return response()->json([
            'data' => collect($errors->items())->map(fn (CellImportError $e) => [
                'source_row_number' => $e->source_row_number,
                'error_code' => $e->error_code,
                'error_message' => $e->error_message,
                'raw_record' => json_decode($e->raw_record, true),
            ])->all(),
            'meta' => ['import_id' => $import->id, 'rejected_rows' => $import->rejected_rows, 'stored' => $errors->total(),
                'current_page' => $errors->currentPage(), 'last_page' => $errors->lastPage()],
        ])->header('Cache-Control', 'no-store');
    }
}
