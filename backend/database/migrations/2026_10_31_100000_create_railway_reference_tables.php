<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reference (timetable) data: providers, stations, trains and their ordered stops.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('railway_providers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 120);
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->json('capabilities')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'priority']);
        });

        Schema::create('stations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();
            $table->string('name', 160);
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('state', 80)->nullable();
            $table->string('railway_zone', 12)->nullable();
            $table->string('address', 255)->nullable();
            // Where this record came from, e.g. "datameet-2016" or "test-fixture".
            $table->string('data_source', 40);
            $table->timestamps();

            $table->index('name');
            $table->index('state');
            $table->index('railway_zone');
        });

        Schema::create('trains', function (Blueprint $table) {
            $table->id();
            $table->string('train_number', 10)->unique();
            $table->string('name', 160);
            $table->string('train_type', 40)->nullable();
            $table->string('railway_zone', 12)->nullable();
            $table->foreignId('source_station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->foreignId('destination_station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->unsignedInteger('distance_km')->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            // Timetable times are Indian local time (Asia/Kolkata), not UTC.
            $table->time('departure_time')->nullable();
            $table->time('arrival_time')->nullable();
            $table->json('classes')->nullable();
            $table->string('return_train_number', 10)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('data_source', 40);
            $table->timestamps();

            $table->index('name');
            $table->index(['train_type', 'is_active']);
            $table->index(['source_station_id', 'destination_station_id']);
        });

        Schema::create('train_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('train_id')->constrained()->cascadeOnDelete();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            // Day of the journey on which the train reaches this stop (1 = departure day).
            $table->unsignedTinyInteger('day_offset')->default(1);
            $table->time('arrival_time')->nullable();
            $table->time('departure_time')->nullable();
            $table->unsignedSmallInteger('halt_minutes')->nullable();
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->timestamps();

            $table->unique(['train_id', 'sequence']);
            $table->index(['station_id', 'departure_time']);
            $table->index(['station_id', 'train_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('train_routes');
        Schema::dropIfExists('trains');
        Schema::dropIfExists('stations');
        Schema::dropIfExists('railway_providers');
    }
};
