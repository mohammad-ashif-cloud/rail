<?php

namespace App\Domain\Providers\Services;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Providers\Models\RailwayProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chooses providers by priority, applies a circuit breaker, records sync logs and caches results.
 */
class ProviderManager
{
    /** @var array<string, RailwayDataProvider> */
    private array $adapters = [];

    /**
     * @param  iterable<RailwayDataProvider>  $adapters
     */
    public function __construct(iterable $adapters)
    {
        foreach ($adapters as $adapter) {
            $this->adapters[$adapter->key()] = $adapter;
        }
    }

    public function adapter(string $key): ?RailwayDataProvider
    {
        return $this->adapters[$key] ?? null;
    }

    /** @return array<string, RailwayDataProvider> */
    public function adapters(): array
    {
        return $this->adapters;
    }

    /**
     * Providers that are switched on in the database AND configured for this environment.
     *
     * @return list<array{model: RailwayProvider, adapter: RailwayDataProvider}>
     */
    public function available(string $capability = 'live_status'): array
    {
        $models = RailwayProvider::query()->where('is_active', true)->orderBy('priority')->get();
        $available = [];

        foreach ($models as $model) {
            $adapter = $this->adapters[$model->key] ?? null;
            if ($adapter && $adapter->isConfigured() && in_array($capability, $adapter->capabilities(), true)) {
                $available[] = ['model' => $model, 'adapter' => $adapter];
            }
        }

        return $available;
    }

    public function hasLiveProvider(bool $includeDemo = false): bool
    {
        foreach ($this->available() as $entry) {
            if ($includeDemo || ! $entry['adapter']->isDemo()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{model: RailwayProvider, adapter: RailwayDataProvider, status: ProviderLiveStatus}|null
     */
    public function liveStatus(string $trainNumber, CarbonImmutable $journeyDate, ?string $only = null): ?array
    {
        foreach ($this->available() as ['model' => $model, 'adapter' => $adapter]) {
            if ($only !== null && $adapter->key() !== $only) {
                continue;
            }
            if ($this->circuitOpen($model)) {
                continue;
            }

            $cacheKey = sprintf('provider:%s:live:%s:%s', $adapter->key(), $trainNumber, $journeyDate->format('Y-m-d'));
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && array_key_exists('status', $cached)) {
                $status = $cached['status'];
            } else {
                $status = $this->call($model, $adapter, 'live_status', fn () => $adapter->liveStatus($trainNumber, $journeyDate));
                if ($status === false) {
                    continue; // failed; try the next provider
                }
                Cache::put($cacheKey, ['status' => $status], (int) config('railverse.providers.cache_seconds'));
            }

            if ($status instanceof ProviderLiveStatus) {
                return ['model' => $model, 'adapter' => $adapter, 'status' => $status];
            }
        }

        return null;
    }

    public function circuitOpen(RailwayProvider $model): bool
    {
        return $model->failure_count >= config('railverse.providers.failure_threshold')
            && $model->last_failure_at !== null
            && $model->last_failure_at->diffInSeconds(now(), true) < config('railverse.providers.cooldown_seconds');
    }

    /**
     * @return mixed|false the callback result, or false when the call failed
     */
    private function call(RailwayProvider $model, RailwayDataProvider $adapter, string $endpoint, callable $callback): mixed
    {
        $started = hrtime(true);

        try {
            $result = $callback();
            $this->log($model, $endpoint, true, 200, $started, null);
            $model->forceFill(['last_success_at' => now(), 'failure_count' => 0])->save();

            return $result;
        } catch (ProviderException $e) {
            $this->recordFailure($model, $endpoint, $started, $e->statusCode, $e->getMessage());
        } catch (Throwable $e) {
            $this->recordFailure($model, $endpoint, $started, null, 'Unexpected '.class_basename($e));
            Log::warning('Railway provider error', ['provider' => $adapter->key(), 'exception' => class_basename($e)]);
        }

        return false;
    }

    private function recordFailure(RailwayProvider $model, string $endpoint, int $started, ?int $status, string $message): void
    {
        $this->log($model, $endpoint, false, $status, $started, $message);
        $model->forceFill(['last_failure_at' => now(), 'failure_count' => $model->failure_count + 1])->save();
    }

    private function log(RailwayProvider $model, string $endpoint, bool $success, ?int $status, int $started, ?string $error): void
    {
        ProviderSyncLog::create([
            'provider_id' => $model->id,
            'endpoint' => $endpoint,
            'success' => $success,
            'response_code' => $status,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            // Messages are built internally and never include credentials.
            'error_message' => $error ? mb_substr($error, 0, 500) : null,
        ]);
    }
}
