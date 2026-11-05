<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Raw GPS points shared by passengers (opt-in, anonymous). Kept for at most an hour (railverse.crowd.retention_minutes)
 * and never exposed individually. No IP address, account or device identifier is stored: `contributor` is an HMAC
 * of a random per-journey token the phone generates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crowd_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->constrained('train_journeys')->cascadeOnDelete();
            $table->char('contributor', 64);
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->unsignedSmallInteger('accuracy_m');
            $table->unsignedSmallInteger('speed_kmh')->nullable();
            // Position along the train's route, from its first station (for ordering and the median).
            $table->decimal('along_km', 8, 2);
            // When the phone took the fix, and when the server received it.
            $table->timestamp('recorded_at');
            $table->timestamp('received_at');

            $table->index(['journey_id', 'received_at']);
            $table->index(['contributor', 'received_at']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crowd_samples');
    }
};
