<?php

use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Tracking\Models\TrainStatusHistory;
use Illuminate\Support\Facades\Schedule;

Schedule::command('railverse:tracking:sync')->everyFiveMinutes()->withoutOverlapping();

// Development only: the command exits immediately unless the demo provider is configured.
Schedule::command('railverse:demo:refresh')->everyMinute()->withoutOverlapping()->environments(['local']);

Schedule::call(function () {
    TrainStatusHistory::query()->where('recorded_at', '<', now()->subDays(30))->delete();
    ProviderSyncLog::query()->where('created_at', '<', now()->subDays(14))->delete();
})->daily()->name('railverse:prune')->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=24')->daily();
