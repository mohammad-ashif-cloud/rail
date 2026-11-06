<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Static cell locations imported from OpenCelliD exports (docs/opencellid-integration.md). Separate from `cell_towers`,
 * which holds cells learned from passengers' phones: a row here is an estimated cell position, never proof that a train
 * or phone used that cell.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cell_dataset_imports', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);
            $table->string('region_code', 32);
            // full = country/full export; diff = daily change file (applied as upserts only).
            $table->string('mode', 8);
            $table->date('snapshot_date')->nullable();
            $table->string('original_filename');
            // Copy of the raw export under storage/app/private (null for dry runs).
            $table->string('stored_path')->nullable();
            $table->char('file_checksum', 64);
            $table->unsignedBigInteger('file_size_bytes')->default(0);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('inserted_rows')->default(0);
            $table->unsignedInteger('updated_rows')->default(0);
            // Already stored with the same or a newer source update time.
            $table->unsignedInteger('unchanged_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('rejected_rows')->default(0);
            $table->unsignedInteger('out_of_region_rows')->default(0);
            // Every rejected row counted by reason ({"invalid_coordinates": 12, ...}); only some rows are stored.
            $table->json('rejection_counts')->nullable();
            // running, completed or failed.
            $table->string('status', 12);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_summary')->nullable();
            $table->timestamps();

            // Explicit name: the generated one exceeds MySQL's 64-character limit.
            $table->index(['source', 'region_code', 'status', 'snapshot_date'], 'cell_imports_sequence_index');
            $table->index('file_checksum');
        });

        Schema::create('cell_locations', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);
            // GSM, UMTS, LTE, NR, NBIOT or CDMA, upper case.
            $table->string('radio_type', 6);
            $table->unsignedSmallInteger('mcc');
            // Export column `net`: MNC (SID for CDMA).
            $table->unsignedSmallInteger('mnc');
            // Export column `area`: LAC (GSM/UMTS), TAC (LTE/NR) or NID (CDMA); meaning depends on radio_type.
            $table->unsignedInteger('area_code');
            // Export column `cell`: up to 36 bits for NR. UMTS: combined RNC + cell id. CDMA: BID.
            $table->unsignedBigInteger('cell_id');
            // Export column `unit` as given: PSC for UMTS, PCI for LTE, empty for GSM/CDMA (see the database format docs).
            $table->unsignedSmallInteger('unit')->nullable();
            // Estimated cell position (not necessarily the physical mast).
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            // Estimated range, not a coverage guarantee.
            $table->unsignedInteger('estimated_range_m')->nullable();
            // Measurements assigned to the cell, not connected devices.
            $table->unsignedInteger('sample_count')->nullable();
            // Deprecated in the source (always 1 / always 0); kept as delivered, signal 0 stored as null.
            $table->unsignedTinyInteger('changeable')->nullable();
            $table->smallInteger('average_signal')->nullable();
            $table->timestamp('source_created_at')->nullable();
            // When the source last saw/updated the cell. Not proof that the cell is on air today.
            $table->timestamp('source_updated_at')->nullable();
            // RailVerse label: high, medium, low or unknown.
            $table->string('quality', 8);
            $table->string('region_code', 32);
            $table->foreignId('last_import_id')->nullable()->constrained('cell_dataset_imports')->nullOnDelete();
            $table->timestamp('imported_at');
            $table->timestamps();

            $table->unique(['source', 'radio_type', 'mcc', 'mnc', 'area_code', 'cell_id'], 'cell_locations_identity_unique');
            $table->index('radio_type');
            $table->index(['mcc', 'mnc']);
            $table->index('mnc');
            $table->index('area_code');
            $table->index('cell_id');
            $table->index('quality');
            $table->index('source_updated_at');
            $table->index('region_code');
            // Viewport and nearby queries: a latitude range scan, longitude checked from the index without a row lookup.
            // A portable B-tree strategy (tests run on SQLite); see docs/opencellid-integration.md "Geographic queries".
            $table->index(['latitude', 'longitude'], 'cell_locations_position_index');
        });

        Schema::create('cell_import_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('cell_dataset_imports')->cascadeOnDelete();
            $table->unsignedInteger('source_row_number');
            $table->string('error_code', 40);
            $table->string('error_message');
            // The rejected CSV row as JSON (truncated). Exports contain no personal data or credentials.
            $table->text('raw_record');
            $table->timestamp('created_at')->nullable();

            $table->index(['import_id', 'error_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cell_import_errors');
        Schema::dropIfExists('cell_locations');
        Schema::dropIfExists('cell_dataset_imports');
    }
};
