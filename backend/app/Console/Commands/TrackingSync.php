<?php

namespace App\Console\Commands;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Models\SavedTrain;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Trains\Models\Train;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('railverse:tracking:sync {--limit=50 : Maximum trains per run (protects provider quotas)}')]
#[Description('Fetch live status from real (non-demo) providers for trains users are watching')]
class TrackingSync extends Command
{
    public function handle(ProviderManager $providers, JourneyRecorder $recorder): int
    {
        $live = collect($providers->available())->reject(fn ($e) => $e['adapter']->isDemo());
        if ($live->isEmpty()) {
            $this->line('No live provider configured; nothing to sync.');

            return self::SUCCESS;
        }

        $trainIds = Alert::query()->where('is_active', true)->distinct()->pluck('train_id')
            ->merge(SavedTrain::query()->distinct()->pluck('train_id'))
            ->unique()
            ->take((int) $this->option('limit'));

        $today = RailwayClock::today();
        $synced = 0;
        foreach (Train::query()->whereIn('id', $trainIds)->with('stops.station')->get() as $train) {
            foreach ($live as $entry) {
                $result = $providers->liveStatus($train->train_number, $today, $entry['adapter']->key());
                if ($result !== null) {
                    $recorder->record($train, $result['status'], $result['model'], $result['adapter']);
                    $synced++;
                    break;
                }
            }
        }

        $this->info("Synced {$synced} of {$trainIds->count()} watched trains.");

        return self::SUCCESS;
    }
}
