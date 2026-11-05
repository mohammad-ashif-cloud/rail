<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where on the network mobile cells are seen from trains, learned from accepted passenger GPS points
 * (docs/crowd-positions.md, "Mobile network cells"). Only running totals per cell are kept: no contributor, journey
 * or individual point, so nothing here can be traced back to a passenger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cell_towers', function (Blueprint $table) {
            $table->id();
            // gsm, wcdma, lte or nr. `area` is the LAC (2G/3G) or TAC (4G/5G); `cid` is up to 36 bits on 5G.
            $table->string('radio', 5);
            $table->unsignedSmallInteger('mcc');
            $table->unsignedSmallInteger('mnc');
            $table->unsignedInteger('area');
            $table->unsignedBigInteger('cid');
            // Sum of the GPS positions it was seen from: the mean is where along the line it is heard.
            $table->unsignedInteger('samples')->default(0);
            $table->decimal('latitude_sum', 16, 6)->default(0);
            $table->decimal('longitude_sum', 16, 6)->default(0);
            // Bounding box of those positions: how far along the line it reaches.
            $table->decimal('min_latitude', 9, 6);
            $table->decimal('max_latitude', 9, 6);
            $table->decimal('min_longitude', 9, 6);
            $table->decimal('max_longitude', 9, 6);
            // A day, not a time, so a row cannot be matched to one passenger's point.
            $table->date('last_seen_on');

            $table->unique(['radio', 'mcc', 'mnc', 'area', 'cid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cell_towers');
    }
};
