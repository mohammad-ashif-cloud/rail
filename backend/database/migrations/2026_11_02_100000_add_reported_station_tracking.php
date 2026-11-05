<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whether the stored station came from the provider's own report or from a timetable projection
        // (delay-only reports and demo data fill it from the projection). Only a reported station may be
        // shown as confirmed station passage. Existing rows default to false: not confirmed.
        Schema::table('train_live_status', function (Blueprint $table) {
            $table->boolean('last_station_reported')->default(false)->after('last_station_id');
        });

        // Actual arrival/departure times the provider reported for one journey, kept so past journeys can
        // be shown from what was observed. Forecast times are never stored here. Timestamps are UTC.
        Schema::create('train_station_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->constrained('train_journeys')->cascadeOnDelete();
            $table->foreignId('provider_id')->nullable()->constrained('railway_providers')->nullOnDelete();
            // The provider's station code and route sequence; matched to our route by code.
            $table->string('station_code', 8);
            $table->unsignedSmallInteger('sequence');
            $table->timestamp('actual_arrival')->nullable();
            $table->timestamp('actual_departure')->nullable();
            $table->integer('arrival_delay_minutes')->nullable();
            $table->integer('departure_delay_minutes')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->unique(['journey_id', 'sequence', 'station_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('train_station_events');
        Schema::table('train_live_status', function (Blueprint $table) {
            $table->dropColumn('last_station_reported');
        });
    }
};
