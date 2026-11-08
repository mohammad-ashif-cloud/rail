<?php

use App\Domain\CellNetwork\Api\TileStatusReclassifier;
use App\Domain\CellNetwork\Models\CellDataCorrection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the single `completed` tile status by states that say how a tile was verified (TileStatus), adds the
 * count-excess fields, and reclassifies every existing `completed` tile from data already stored
 * (TileStatusReclassifier: audited, idempotent, no API request, cells and parent/child links untouched).
 *
 * Re-runnable after a partial failure on MySQL (DDL is not transactional there): every schema step checks whether it
 * already happened. See docs/opencellid-api-acquisition.md "Migration recovery".
 */
return new class extends Migration
{
    public function up(): void
    {
        // Longest status: completed_with_tolerance_gap (28).
        Schema::table('cell_api_tiles', function (Blueprint $table) {
            $table->string('status', 32)->default('pending')->change();
        });
        if (! Schema::hasColumn('cell_api_tiles', 'excess_cells')) {
            Schema::table('cell_api_tiles', function (Blueprint $table) {
                // Count excess: unique records received beyond getInAreaSize's count.
                $table->unsignedInteger('excess_cells')->nullable()->after('gap_percent');
            });
        }
        if (! Schema::hasColumn('cell_api_tiles', 'excess_percent')) {
            Schema::table('cell_api_tiles', function (Blueprint $table) {
                $table->decimal('excess_percent', 5, 2)->nullable()->after('excess_cells');
            });
        }

        app(TileStatusReclassifier::class)->reclassify();
    }

    /**
     * Back to the single `completed` status. The audit trail is kept, and each reversal is itself recorded with the
     * excess values that the dropped columns held.
     */
    public function down(): void
    {
        $finished = ['completed_verified', 'completed_unverified', 'completed_with_tolerance_gap', 'completed_with_count_excess'];
        DB::table('cell_api_tiles')->whereIn('status', $finished)->orderBy('id')->chunkById(500, function ($tiles) {
            foreach ($tiles as $tile) {
                CellDataCorrection::log('cell_api_tiles', $tile->id, 'status', $tile->status, 'completed',
                    'Rollback of 2026_11_08_100000; excess_cells='.var_export($tile->excess_cells, true).', excess_percent='.var_export($tile->excess_percent, true).'.');
            }
        });
        DB::table('cell_api_tiles')->whereIn('status', $finished)->update(['status' => 'completed']);
        Schema::table('cell_api_tiles', function (Blueprint $table) {
            $table->dropColumn(['excess_cells', 'excess_percent']);
        });
        // The status column stays 32 wide: narrowing it gains nothing and could fail on long values.
    }
};
