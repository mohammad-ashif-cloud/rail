<?php

use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Tracking\Models\TrainStatusHistory;
use Illuminate\Support\Facades\Schedule;

// Every 15 min keeps a watched running train to ~4 calls/hour; the daily budget caps the total.
Schedule::command('railverse:tracking:sync')->everyFifteenMinutes()->withoutOverlapping();

// Development only: the command exits immediately unless the demo provider is configured.
Schedule::command('railverse:demo:refresh')->everyMinute()->withoutOverlapping()->environments(['local']);

Schedule::call(function () {
    TrainStatusHistory::query()->where('recorded_at', '<', now()->subDays(30))->delete();
    ProviderSyncLog::query()->where('created_at', '<', now()->subDays(14))->delete();
})->daily()->name('railverse:prune')->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=24')->daily();
