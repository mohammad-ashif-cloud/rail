<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The provider's current timetable for the next halt. Our open dataset is from about 2016 and many
     * timings have changed since, so the provider's scheduled time is preferred when it sends one.
     */
    public function up(): void
    {
        Schema::table('train_live_status', function (Blueprint $table) {
            $table->timestamp('next_scheduled_arrival')->nullable()->after('next_station_id');
        });
    }

    public function down(): void
    {
        Schema::table('train_live_status', function (Blueprint $table) {
            $table->dropColumn('next_scheduled_arrival');
        });
    }
};
