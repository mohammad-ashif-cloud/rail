<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seeds configuration data only. Railway reference data comes from the open dataset:
     *   .\rv.cmd import-data
     * No real-world trains or stations are invented here.
     */
    public function run(): void
    {
        $this->call(RailwayProviderSeeder::class);

        $this->command?->info('Providers seeded. Import railway reference data with: .\\rv.cmd import-data');
    }
}
