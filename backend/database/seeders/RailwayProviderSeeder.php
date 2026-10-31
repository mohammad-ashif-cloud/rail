<?php

namespace Database\Seeders;

use App\Domain\Providers\Models\RailwayProvider;
use Illuminate\Database\Seeder;

/**
 * Provider registry. `is_active` is an operator kill-switch; a provider is only used when it is
 * also configured for the environment (credentials / env flags, see config/railverse.php).
 */
class RailwayProviderSeeder extends Seeder
{
    public function run(): void
    {
        $providers = [
            ['key' => 'railradar', 'name' => 'RailRadar API', 'priority' => 10, 'capabilities' => ['live_status']],
            ['key' => 'demo', 'name' => 'Demo provider (development only)', 'priority' => 900, 'capabilities' => ['live_status']],
        ];

        foreach ($providers as $provider) {
            RailwayProvider::query()->updateOrCreate(
                ['key' => $provider['key']],
                [...$provider, 'is_active' => true],
            );
        }
    }
}
