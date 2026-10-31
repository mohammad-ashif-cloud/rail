<?php

namespace App\Domain\Alerts\Jobs;

use App\Domain\Alerts\Services\AlertEvaluator;
use App\Domain\Tracking\Models\TrainLiveStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EvaluateTrainAlerts implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $liveStatusId) {}

    public function handle(AlertEvaluator $evaluator): void
    {
        $live = TrainLiveStatus::query()->find($this->liveStatusId);
        if ($live !== null) {
            $evaluator->evaluate($live);
        }
    }
}
