<?php

namespace App\Domain\Alerts\Services;

use App\Domain\Alerts\Models\Alert;
use App\Domain\Alerts\Notifications\TrainAlertNotification;
use App\Domain\Railway\Enums\AlertType;
use App\Domain\Railway\Enums\LocationType;
use App\Domain\Tracking\Models\TrainLiveStatus;

/**
 * Triggers user alerts from provider-observed status only (reported or estimated),
 * never from timetable projections or demo data.
 */
class AlertEvaluator
{
    public function evaluate(TrainLiveStatus $live): int
    {
        if (! in_array($live->location_type, [LocationType::Reported, LocationType::Estimated], true)) {
            return 0;
        }

        $live->loadMissing('journey.train', 'nextStation');
        $train = $live->journey->train;
        $cooldown = now()->subMinutes((int) config('railverse.alerts.cooldown_minutes'));
        $sent = 0;

        $alerts = Alert::query()
            ->where('train_id', $train->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('last_triggered_at')->orWhere('last_triggered_at', '<', $cooldown))
            ->with('user', 'station')
            ->get();

        foreach ($alerts as $alert) {
            $message = match ($alert->alert_type) {
                AlertType::DelayExceeds => $live->delay_minutes !== null && $live->delay_minutes >= (int) $alert->threshold_minutes
                    ? sprintf('%s %s is running %d min late (threshold %d min).', $train->train_number, $train->name, $live->delay_minutes, $alert->threshold_minutes)
                    : null,
                AlertType::ApproachingStation => $alert->station_id !== null && $live->next_station_id === $alert->station_id
                    ? sprintf('%s %s is approaching %s.', $train->train_number, $train->name, $alert->station?->name)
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
