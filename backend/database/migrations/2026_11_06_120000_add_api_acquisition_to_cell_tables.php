<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cell locations collected through the OpenCelliD area API (docs/opencellid-api-acquisition.md), next to the country
 * export. Additive and backward compatible: existing rows are export rows with coordinates as delivered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cell_locations', function (Blueprint $table) {
            // export (country/full CSV), area_api (cell/getInArea) or cell_api (cell/get). Decides update precedence.
            $table->string('acquisition_method', 12)->default('export')->after('source');
            // export_as_delivered, coarse_api_estimate (2 decimals, MCC 404-406) or api_rounded. Not a coverage range.
            $table->string('coordinate_precision', 24)->default('export_as_delivered')->after('longitude');
            // Decimals the source documents for these coordinates (null: as delivered in the export).
            $table->unsignedTinyInteger('coordinate_decimals')->nullable()->after('coordinate_precision');
            // When RailVerse received an API record (API records carry no created/updated time).
            $table->timestamp('source_retrieved_at')->nullable()->after('source_updated_at');
            // API fields with no column of their own (rnc, cid, tac, sid, nid, bid), as returned.
            $table->json('source_metadata')->nullable()->after('source_retrieved_at');

            $table->index('acquisition_method');
        });

        Schema::table('cell_dataset_imports', function (Blueprint $table) {
            $table->string('acquisition_method', 12)->default('export')->after('mode');
            // API runs: the run's filters (mcc, mnc, radio, tile size, corridor).
            $table->json('filters')->nullable()->after('acquisition_method');
            $table->unsignedInteger('api_requests')->default(0)->after('rejection_counts');
            $table->unsignedInteger('api_credits')->default(0)->after('api_requests');
            $table->unsignedInteger('api_failed_requests')->default(0)->after('api_credits');
        });

        // One row per bounding box queried through cell/getInArea: what is done, so an interrupted run resumes.
        Schema::create('cell_api_tiles', function (Blueprint $table) {
            $table->id();
            $table->string('region_code', 32);
            // Hash of the filters and tile size: a different filter set is a different grid.
            $table->char('grid_hash', 16);
            // Root tiles "r<row>c<col>"; children append "/<quadrant>".
            $table->string('tile_key', 64);
            $table->foreignId('parent_id')->nullable()->constrained('cell_api_tiles')->cascadeOnDelete();
            $table->unsignedTinyInteger('depth')->default(0);
            $table->decimal('min_lat', 9, 6);
            $table->decimal('min_lng', 9, 6);
            $table->decimal('max_lat', 9, 6);
            $table->decimal('max_lng', 9, 6);
            $table->unsignedInteger('area_m2');
            // pending, in_progress, completed, partial (count gap at the smallest size), split, failed.
            $table->string('status', 12)->default('pending');
            // From cell/getInAreaSize, only when the first page was full.
            $table->unsignedInteger('expected_count')->nullable();
            $table->unsignedInteger('next_offset')->default(0);
            $table->unsignedInteger('fetched_rows')->default(0);
            $table->unsignedInteger('unique_cells')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            // Short hashes of identities already returned for this tile (duplicate detection across resumed pages).
            $table->mediumText('seen_identities')->nullable();
            $table->unsignedInteger('credits_used')->default(0);
            $table->unsignedTinyInteger('failures')->default(0);
            $table->string('last_error')->nullable();
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['region_code', 'grid_hash', 'tile_key']);
            $table->index(['region_code', 'grid_hash', 'status']);
        });

        // Every HTTP request made to the OpenCelliD API: the credit ledger. Never stores the API key.
        Schema::create('cell_api_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->nullable()->constrained('cell_dataset_imports')->nullOnDelete();
            $table->foreignId('tile_id')->nullable()->constrained('cell_api_tiles')->nullOnDelete();
            $table->string('endpoint', 32);
            // Query without the key.
            $table->json('params');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->smallInteger('app_error_code')->nullable();
            // ok, not_found, invalid_key, daily_limit, invalid_input, server_error, unreachable
            $table->string('outcome', 16);
            $table->unsignedInteger('result_count')->nullable();
            // Assumed cost (config opencellid.api.credits_per_request); the docs do not price endpoints separately.
            $table->unsignedTinyInteger('credits')->default(1);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('requested_at');

            $table->index('requested_at');
            $table->index(['outcome', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cell_api_requests');
        Schema::dropIfExists('cell_api_tiles');
        Schema::table('cell_dataset_imports', function (Blueprint $table) {
            $table->dropColumn(['acquisition_method', 'filters', 'api_requests', 'api_credits', 'api_failed_requests']);
        });
        Schema::table('cell_locations', function (Blueprint $table) {
            $table->dropIndex(['acquisition_method']);
            $table->dropColumn(['acquisition_method', 'coordinate_precision', 'coordinate_decimals', 'source_retrieved_at', 'source_metadata']);
        });
    }
};
