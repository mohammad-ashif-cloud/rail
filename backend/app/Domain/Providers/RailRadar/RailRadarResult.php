<?php

namespace App\Domain\Providers\RailRadar;

/**
 * Outcome of one RailRadar request. `data` is the envelope's `data` (possibly transformed by the caller);
 * nothing is ever filled in when the provider had no answer.
 */
final readonly class RailRadarResult
{
    public const OK = 'ok';

    /** The provider answered 404: no such train/station/record (or no run on that date). */
    public const NOT_FOUND = 'not_found';

    /** Configured but the call failed, the circuit is open, the provider asked us to back off, or the budget is spent. */
    public const UNAVAILABLE = 'unavailable';

    /** RailRadar is not enabled in this environment. */
    public const DISABLED = 'disabled';

    /**
     * @param  ?string  $fetchedAt  when we received it (UTC, ISO 8601); cached results keep the original time
     * @param  ?string  $source  the provider's meta.source (e.g. database, hybrid, prs, external)
     */
    public function __construct(
        public string $status,
        public mixed $data = null,
        public ?string $fetchedAt = null,
        public ?string $source = null,
    ) {}

    public function ok(): bool
    {
        return $this->status === self::OK;
    }

    /** @return array{status: string, data: mixed, fetched_at: ?string, source: ?string} */
    public function toCache(): array
    {
        return ['status' => $this->status, 'data' => $this->data, 'fetched_at' => $this->fetchedAt, 'source' => $this->source];
    }

    /** @param  array<string, mixed>  $cached */
    public static function fromCache(array $cached): self
    {
        return new self($cached['status'], $cached['data'] ?? null, $cached['fetched_at'] ?? null, $cached['source'] ?? null);
    }
}
