<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

#[Signature('railverse:dataset:download {--force : Re-download files that already exist}')]
#[Description('Download the CC0 datameet/railways open dataset into storage/app/datasets')]
class DatasetDownload extends Command
{
    public function handle(): int
    {
        $config = config('railverse.dataset');
        $disk = Storage::disk('local');
        $disk->makeDirectory($config['storage_path']);

        foreach ($config['files'] as $file) {
            $relative = $config['storage_path'].'/'.$file;
            if ($disk->exists($relative) && ! $this->option('force')) {
                $this->line("Exists, skipping: {$file}");

                continue;
            }

            $this->info("Downloading {$file} ...");
            // Written in place (no rename): renames on Windows bind mounts are not immediately visible.
            $target = $disk->path($relative);
            $response = Http::timeout(300)->sink($target)->get($config['raw_base_url'].'/'.$file);

            if (! $response->successful()) {
                @unlink($target);
                $this->error("Failed to download {$file}: HTTP {$response->status()}");

                return self::FAILURE;
            }
            $this->line('  '.round(strlen($response->body()) / 1048576, 1).' MB');
        }

        $this->info('Dataset ready. License: '.$config['license'].' — '.$config['url']);

        return self::SUCCESS;
    }
}
