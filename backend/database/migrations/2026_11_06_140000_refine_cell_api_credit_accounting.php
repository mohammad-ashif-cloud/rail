<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Credit accounting separates what RailVerse knows (HTTP requests it sent) from what it estimates (credits per
 * endpoint, config opencellid.api.credit_estimates), what the provider reports (none so far) and what the owner reads
 * on the OpenCelliD dashboard (reconciliations). See docs/opencellid-api-acquisition.md "Credit accounting".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cell_api_requests', function (Blueprint $table) {
            // reserved: budget held before sending (counted at its worst case); settled: answered; cancelled: never sent.
            $table->string('status', 10)->default('settled')->after('outcome');
            // Worst case held before the request (e.g. getInArea: limit × per-result estimate).
            $table->unsignedInteger('reserved_credits')->default(0)->after('result_count');
            // Estimate after the answer, from the per-endpoint model. Never presented as exact.
            $table->unsignedInteger('estimated_credits')->default(0)->after('reserved_credits');
            // Only if the provider ever reports a cost in its response (it does not today).
            $table->unsignedInteger('provider_credits')->nullable()->after('estimated_credits');
            // Which estimate rule produced estimated_credits.
            $table->string('credit_basis', 48)->nullable()->after('provider_credits');
            $table->index(['status', 'requested_at']);
        });

        // Re-estimate the rows logged under the old "1 credit per request" assumption with the per-endpoint model.
        DB::table('cell_api_requests')->where('endpoint', '/cell/getInArea')->where('outcome', 'ok')
            ->update(['estimated_credits' => DB::raw('COALESCE(result_count, 0)'), 'credit_basis' => 'estimate:per_result (backfill)']);
        DB::table('cell_api_requests')->where('endpoint', '/cell/getInAreaSize')->where('outcome', 'ok')
            ->update(['estimated_credits' => 2, 'credit_basis' => 'estimate:per_request (backfill)']);
        DB::table('cell_api_requests')->where(fn ($q) => $q->where('endpoint', '/cell/get')->orWhere('outcome', '!=', 'ok'))
            ->update(['estimated_credits' => 1, 'credit_basis' => 'estimate:conservative (backfill)']);

        Schema::table('cell_api_requests', function (Blueprint $table) {
            $table->dropColumn('credits');
        });

        // Usage totals the owner copied from the OpenCelliD dashboard, compared with local logs at that moment.
        Schema::create('cell_api_usage_reconciliations', function (Blueprint $table) {
            $table->id();
            // The dashboard's day (assumed UTC; to be confirmed with the provider).
            $table->date('usage_date');
            $table->unsignedInteger('dashboard_requests');
            $table->unsignedInteger('dashboard_credits');
            // {"/cell/getInArea": {"requests": 12, "credits": 288}, ...}
            $table->json('dashboard_endpoints');
            // Daily limit shown on the dashboard, if entered.
            $table->unsignedInteger('dashboard_daily_limit')->nullable();
            // Local figures for the same day when the entry was made.
            $table->unsignedInteger('local_requests');
            $table->unsignedInteger('local_estimated_credits');
            $table->json('local_endpoints');
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['usage_date', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cell_api_usage_reconciliations');
        Schema::table('cell_api_requests', function (Blueprint $table) {
            $table->unsignedTinyInteger('credits')->default(1);
        });
        DB::table('cell_api_requests')->update(['credits' => 1]);
        Schema::table('cell_api_requests', function (Blueprint $table) {
            $table->dropIndex(['status', 'requested_at']);
            $table->dropColumn(['status', 'reserved_credits', 'estimated_credits', 'provider_credits', 'credit_basis']);
        });
    }
};
