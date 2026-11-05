<?php

namespace App\Console\Commands;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Models\SavedTrain;
use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Tracking\Models\TrainJourney;
use App\Domain\Tracking\Services\JourneyRecorder;
use App\Domain\Tracking\Services\TimetableProjector;
use App\Domain\Trains\Models\Train;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('railverse:tracking:sync {--limit=50 : Maximum trains per run (protects provider quotas)}')]
#[Description('Fetch live status from real (non-demo) providers for watched trains that may be running today')]
class TrackingSync extends Command
{
    /** Trains departing within this window are synced, so "not started" and early delays are caught. */
    private const BEFORE_DEPARTURE_MINUTES = 30;

    /** Late trains keep running after their timetabled arrival; keep syncing them this long. */
    private const AFTER_ARRIVAL_HOURS = 12;

    public function handle(ProviderManager $providers, JourneyRecorder $recorder, TimetableProjector $projector): int
    {
        $live = collect($providers->available())->reject(fn ($e) => $e['adapter']->isDemo());
        if ($live->isEmpty()) {
            $this->line('No live provider configured; nothing to sync.');

            return self::SUCCESS;
        }

        $trainIds = Alert::query()->where('is_active', true)->distinct()->pluck('train_id')
            ->merge(SavedTrain::query()->distinct()->pluck('train_id'))
            ->unique();

        $today = RailwayClock::today();
        $now = RailwayClock::now();
        $finished = TrainJourney::query()
            ->whereIn('train_id', $trainIds)
            ->whereDate('journey_date', $today->format('Y-m-d'))
            ->whereIn('running_status', [RunningStatus::Completed, RunningStatus::Cancelled])
            ->pluck('train_id')
            ->all();

        $candidates = Train::query()
            ->whereIn('id', $trainIds)
            ->whereNotIn('id', $finished)
            ->with('stops.station')
            ->get()
            ->filter(fn (Train $train) => $projector->project($train, $today, $now->addMinutes(self::BEFORE_DEPARTURE_MINUTES))->status !== RunningStatus::NotStarted
                && $projector->project($train, $today, $now->subHours(self::AFTER_ARRIVAL_HOURS))->status !== RunningStatus::Completed)
            ->take((int) $this->option('limit'));

        $synced = 0;
        foreach ($candidates as $train) {
            foreach ($live as $entry) {
                if (! $this->withinSyncShare($providers, $entry['adapter'])) {
                    continue;
                }
                $result = $providers->liveStatus($train->train_number, $today, $entry['adapter']->key());
                if ($result !== null) {
                    $recorder->record($train, $result['status'], $result['model'], $result['adapter']);
                    $synced++;
                    break;
                }
            }
        }

        $this->info("Synced {$synced} of {$candidates->count()} watched trains running today ({$trainIds->count()} watched).");

        return self::SUCCESS;
    }

    /**
     * Leave part of the daily budget for visitors opening a train page.
     */
    private function withinSyncShare(ProviderManager $providers, RailwayDataProvider $adapter): bool
    {
        $remaining = $providers->budgetRemaining($adapter);
        if ($remaining === null) {
            return true;
        }
        $budget = (int) config("railverse.providers.{$adapter->key()}.daily_budget");
        $share = (float) config("railverse.providers.{$adapter->key()}.sync_share", 0.5);

        return $remaining > $budget * (1 - $share);
    }
}
