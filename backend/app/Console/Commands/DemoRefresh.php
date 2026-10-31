<?php

namespace App\Console\Commands;

use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Trains\Models\Train;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('railverse:demo:refresh')]
#[Description('DEVELOPMENT ONLY: refresh demo journeys (timetable projections labelled as demo)')]
class DemoRefresh extends Command
{
    public function handle(ProviderManager $providers, JourneyRecorder $recorder): int
    {
        $demo = collect($providers->available())->first(fn ($e) => $e['adapter']->isDemo());
        if ($demo === null) {
            $this->warn('Demo provider is not configured (requires RAILVERSE_DEMO_PROVIDER=true and a non-production APP_ENV).');

            return self::SUCCESS;
        }

        // Sample: trains whose every stop has coordinates, chosen deterministically.
        $sample = Train::query()
            ->where('is_active', true)
            ->whereHas('stops')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('train_routes')
                    ->join('stations', 'stations.id', '=', 'train_routes.station_id')
                    ->whereColumn('train_routes.train_id', 'trains.id')
                    ->whereNull('stations.latitude');
            })
            ->orderBy('train_number')
            ->limit((int) config('railverse.providers.demo.sample_size'))
            ->with('stops.station')
            ->get();

        $today = RailwayClock::today();
        $recorded = 0;
        foreach ($sample as $train) {
            // A journey may have started on any of the previous days for multi-day trains.
            foreach ([0, 1, 2] as $daysBack) {
                $date = $today->subDays($daysBack);
                $status = $demo['adapter']->liveStatus($train->train_number, $date);
                if ($status && $status->hasPosition()) {
                    $recorder->record($train, $status, $demo['model'], $demo['adapter']);
                    $recorded++;
                    break;
                }
            }
        }

        $this->info("Demo journeys refreshed: {$recorded} of {$sample->count()} sampled trains on the move per timetable.");

        return self::SUCCESS;
    }
}
