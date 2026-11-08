<?php

use App\Domain\CellNetwork\Api\KnownGapReclassifier;
use App\Domain\CellNetwork\Api\RunCreditCorrector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fixes from the 2026-11-06 collection audit (docs/opencellid-api-acquisition.md "Audit 2026-11-06"):
 *
 * - cell_data_corrections: an audit trail for data corrected after the fact (old value, new value, reason).
 * - cell_api_tiles: status `partial_with_known_gap` (paged to the end, a known count gap recorded) and its gap fields.
 * - cell_api_usage_reconciliations: explicit corrections (an entry can supersede an earlier one, with a reason).
 * - Data: API runs' api_credits re-derived from the request log (RunCreditCorrector); tiles that were split only
 *   because of a small gap after full paging, and whose quadrants were never fetched, become known-gap tiles
 *   (KnownGapReclassifier). Both are idempotent and write an audit row per change. Cell records are not touched.
 *
 * Re-runnable after a partial failure on MySQL (DDL is not transactional there): every schema step checks whether it
 * already happened. See docs/opencellid-api-acquisition.md "Migration recovery".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cell_data_corrections')) {
            Schema::create('cell_data_corrections', function (Blueprint $table) {
                $table->id();
                $table->string('subject_table', 64);
                $table->unsignedBigInteger('subject_id');
                $table->string('field', 64);
                $table->text('old_value')->nullable();
                $table->text('new_value')->nullable();
                $table->string('reason', 500);
                $table->timestamp('applied_at');
                $table->timestamps();

                $table->index(['subject_table', 'subject_id']);
            });
        }

        // Room for `partial_with_known_gap` (widened again by 2026_11_08_100000).
        Schema::table('cell_api_tiles', function (Blueprint $table) {
            $table->string('status', 24)->default('pending')->change();
        });
        if (! Schema::hasColumn('cell_api_tiles', 'gap_cells')) {
            Schema::table('cell_api_tiles', function (Blueprint $table) {
                // Shortfall: expected_count − unique_cells, as a share of expected_count, and when it was found.
                $table->unsignedInteger('gap_cells')->nullable()->after('duplicate_rows');
                $table->decimal('gap_percent', 5, 2)->nullable()->after('gap_cells');
                $table->timestamp('gap_recorded_at')->nullable()->after('gap_percent');
            });
        }

        if (! Schema::hasColumn('cell_api_usage_reconciliations', 'corrects_id')) {
            Schema::table('cell_api_usage_reconciliations', function (Blueprint $table) {
                // A correction entry names the entry it replaces and says why; the replaced entry stays, marked superseded.
                $table->foreignId('corrects_id')->nullable()->after('note')->constrained('cell_api_usage_reconciliations')->nullOnDelete();
                $table->string('correction_reason', 500)->nullable()->after('corrects_id');
                $table->foreignId('superseded_by')->nullable()->after('correction_reason')->constrained('cell_api_usage_reconciliations')->nullOnDelete();
            });
        }

        app(RunCreditCorrector::class)->correct();
        app(KnownGapReclassifier::class)->reclassify();
    }

    /**
     * Removes the new columns. Data corrections are not reversed automatically, and the audit trail is never dropped
     * once it holds rows (it keeps the old values needed to reverse them by hand).
     */
    public function down(): void
    {
        Schema::table('cell_api_usage_reconciliations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('superseded_by');
            $table->dropConstrainedForeignId('corrects_id');
            $table->dropColumn('correction_reason');
        });
        Schema::table('cell_api_tiles', function (Blueprint $table) {
            $table->dropColumn(['gap_cells', 'gap_percent', 'gap_recorded_at']);
        });
        if (Schema::hasTable('cell_data_corrections') && ! DB::table('cell_data_corrections')->exists()) {
            Schema::drop('cell_data_corrections');
        }
    }
};
