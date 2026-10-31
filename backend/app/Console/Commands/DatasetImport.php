<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DatameetImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

#[Signature('railverse:dataset:import {--path= : Directory containing stations.json, trains.json, schedules.json}')]
#[Description('Import the datameet/railways open dataset (stations, trains, schedules)')]
class DatasetImport extends Command
{
    public function handle(DatameetImporter $importer): int
    {
        ini_set('memory_limit', '3G');
        $path = $this->option('path') ?: Storage::disk('local')->path(config('railverse.dataset.storage_path'));

        $started = microtime(true);
        $result = $importer->import($path, fn (string $m) => $this->line($m));

        Cache::forget('radar:overview:counts');
        Cache::forget('radar:network:version');

        $this->table(['metric', 'count'], collect($result)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info(sprintf('Import finished in %.1fs', microtime(true) - $started));

        return self::SUCCESS;
    }
}
