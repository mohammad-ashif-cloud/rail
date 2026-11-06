<?php

namespace App\Domain\CellNetwork\Api;

/** Outcome of one HTTP request to the OpenCelliD API, as observed (status, application error code, body). */
final class ApiCallResult
{
    /**
     * @param  string  $outcome  ok, not_found, invalid_key, daily_limit, invalid_input, server_error or unreachable
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?int $httpStatus,
        public readonly ?int $appErrorCode,
        public readonly ?array $body,
        public readonly int $durationMs,
        public readonly ?string $message = null,
        // A cost reported by the provider in the response. The API reports none today; kept for when it does.
        public readonly ?int $providerCredits = null,
    ) {}

    public function ok(): bool
    {
        return $this->outcome === 'ok';
    }

    /** Worth retrying after a pause. Code 1 from an area endpoint is documented to accompany temporary outages. */
    public function transient(): bool
    {
        return in_array($this->outcome, ['server_error', 'unreachable', 'not_found'], true);
    }
}
