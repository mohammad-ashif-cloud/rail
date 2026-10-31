<?php

namespace App\Domain\Tracking\Services;

use App\Domain\Railway\Enums\Freshness;
use App\Domain\Railway\Enums\LocationType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class FreshnessEvaluator
{
    /**
     * @return array{state: string, age_seconds: ?int}
     */
    public function evaluate(?CarbonInterface $reportedAt, LocationType $type, ?CarbonImmutable $now = null): array
    {
        if ($type === LocationType::Scheduled) {
            return ['state' => Freshness::NotApplicable->value, 'age_seconds' => null];
        }

        if ($reportedAt === null) {
            return ['state' => Freshness::Unknown->value, 'age_seconds' => null];
        }

        $now ??= CarbonImmutable::now('UTC');
        $age = max(0, $now->getTimestamp() - $reportedAt->getTimestamp());

        $state = match (true) {
            $age <= config('railverse.freshness.fresh_seconds') => Freshness::Fresh,
            $age <= config('railverse.freshness.stale_seconds') => Freshness::Stale,
            default => Freshness::Expired,
        };

        return ['state' => $state->value, 'age_seconds' => $age];
    }
}
