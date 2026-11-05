<?php

namespace App\Domain\Providers\RailRadar;

/**
 * The API shape for provider-backed features: `data` (null unless the provider answered) and `meta` saying
 * where it came from, when it was fetched, and why it is missing when it is.
 */
final class ProviderPayload
{
    /**
     * @param  callable(mixed): mixed  $map  normalises the provider's data (only called when status is ok)
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public static function wrap(RailRadarResult $result, callable $map, string $notice, bool $verified = true): array
    {
        $data = $result->ok() ? $map($result->data) : null;
        $status = $result->ok() && $data === null ? RailRadarResult::NOT_FOUND : $result->status;

        return [
            'data' => $status === RailRadarResult::OK ? $data : null,
            'meta' => [
                'status' => $status,
                'provider' => ['key' => RailRadarClient::KEY, 'name' => 'RailRadar API', 'is_demo' => false],
                'fetched_at' => $result->fetchedAt,
                'notice' => $notice,
                // false = mapped from the provider documentation only, not yet checked against a real response.
                'verified_mapping' => $verified,
                'message' => match ($status) {
                    RailRadarResult::OK => null,
                    RailRadarResult::NOT_FOUND => 'No data is available for this request.',
                    RailRadarResult::DISABLED => 'Live railway data is not enabled.',
                    default => 'Live railway data is temporarily unavailable. Please try again later.',
                },
            ],
        ];
    }
}
