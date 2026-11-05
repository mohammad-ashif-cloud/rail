<?php

namespace App\Domain\Alerts\Services;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Notifications\TrainAlertNotification;
use App\Domain\Providers\Services\ProviderManager;
use App\Domain\Railway\Enums\AlertType;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Tracking\Models\TrainLiveStatus;

/**
 * Triggers user alerts from provider-observed status only (reported or estimated position, or a provider-reported
 * cancellation), never from timetable projections or demo data.
 */
class AlertEvaluator
{
    public function __construct(private readonly ProviderManager $providers) {}

    public function evaluate(TrainLiveStatus $live): int
    {
        $live->loadMissing('journey.train', 'nextStation', 'provider');
        if ($live->provider === null || (bool) $this->providers->adapter($live->provider->key)?->isDemo()) {
            return 0;
        }

        $cancelled = $live->journey->running_status === RunningStatus::Cancelled;
        if (! $cancelled && ! in_array($live->location_type, [LocationType::Reported, LocationType::Estimated], true)) {
            return 0;
        }

        $train = $live->journey->train;
        $sent = 0;

        $alerts = Alert::query()
            ->where('train_id', $train->id)
            ->where('is_active', true)
            ->with('user', 'station')
            ->get();

        foreach ($alerts as $alert) {
            $cooldownMinutes = $alert->alert_type === AlertType::Cancelled
                ? (int) config('railverse.alerts.cancellation_cooldown_minutes')
                : (int) config('railverse.alerts.cooldown_minutes');
            if ($alert->last_triggered_at !== null && $alert->last_triggered_at->gt(now()->subMinutes($cooldownMinutes))) {
                continue;
            }

            $message = match ($alert->alert_type) {
                AlertType::DelayExceeds => ! $cancelled && $live->delay_minutes !== null && $live->delay_minutes >= (int) $alert->threshold_minutes
                    ? sprintf('%s %s is running %d min late (threshold %d min).', $train->train_number, $train->name, $live->delay_minutes, $alert->threshold_minutes)
                    : null,
                AlertType::ApproachingStation => ! $cancelled && $alert->station_id !== null && $live->next_station_id === $alert->station_id
                    ? sprintf('%s %s is approaching %s.', $train->train_number, $train->name, $alert->station?->name)
                    : null,
                AlertType::Cancelled => $cancelled
                    // "Reported" says what kind of information it is; the data source is not named to users.
                    ? sprintf('%s %s on %s is reported cancelled.', $train->train_number, $train->name, $live->journey->journey_date->format('j M Y'))
                    : null,
            };

            if ($message === null) {
                continue;
            }

            $alert->user->notify(new TrainAlertNotification($alert, $live, $message));
            $alert->forceFill(['last_triggered_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }
}
