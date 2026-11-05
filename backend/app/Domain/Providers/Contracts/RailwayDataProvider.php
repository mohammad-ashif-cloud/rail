<?php

namespace App\Domain\Providers\Contracts;

use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use Carbon\CarbonImmutable;

/**
 * A source of live railway information. Implementations must never fabricate data:
 * return null when the source has nothing, throw ProviderException when the source fails.
 */
interface RailwayDataProvider
{
    /** Stable identifier, matches railway_providers.key. */
    public function key(): string;

    public function displayName(): string;

    /** Credentials present and enabled for this environment. */
    public function isConfigured(): bool;

    /** Demo providers are for development only and must be labelled in the UI. */
    public function isDemo(): bool;

    /** @return list<string> e.g. ['live_status'] */
    public function capabilities(): array;

    /** Attribution and caveats shown with this provider's data, e.g. that it is crowdsourced. */
    public function sourceNote(): ?string;

    /**
     * @throws ProviderException
     */
    public function liveStatus(string $trainNumber, CarbonImmutable $journeyDate): ?ProviderLiveStatus;
}
