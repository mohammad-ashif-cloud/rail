<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journey tracking: one journey per train per date, its latest status, and status history.
 * All timestamps are stored in UTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('train_journeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('train_id')->constrained()->cascadeOnDelete();
            // Date the train departs its source station, in Asia/Kolkata.
            $table->date('journey_date');
            $table->string('running_status', 20)->default('unknown');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['train_id', 'journey_date']);
            $table->index(['journey_date', 'running_status']);
        });

        Schema::create('train_live_status', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->unique()->constrained('train_journeys')->cascadeOnDelete();
            $table->foreignId('provider_id')->nullable()->constrained('railway_providers')->nullOnDelete();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedSmallInteger('speed_kmh')->nullable();
            $table->integer('delay_minutes')->nullable();
            // reported | estimated | scheduled | unknown
            $table->string('location_type', 12)->default('unknown');
            $table->foreignId('last_station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->foreignId('next_station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->string('status_text', 255)->nullable();
            $table->timestamp('last_reported_at')->nullable();
            $table->timestamps();

            $table->index(['location_type', 'last_reported_at']);
        });

        Schema::create('train_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->constrained('train_journeys')->cascadeOnDelete();
            $table->foreignId('provider_id')->nullable()->constrained('railway_providers')->nullOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('location_type', 12)->default('unknown');
            $table->string('status', 20);
            $table->integer('delay_minutes')->nullable();
            $table->timestamp('recorded_at');

            $table->index(['journey_id', 'recorded_at']);
        });

        Schema::create('provider_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('railway_providers')->cascadeOnDelete();
            $table->string('endpoint', 160);
            $table->boolean('success');
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['provider_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_sync_logs');
        Schema::dropIfExists('train_status_history');
        Schema::dropIfExists('train_live_status');
        Schema::dropIfExists('train_journeys');
    }
};
