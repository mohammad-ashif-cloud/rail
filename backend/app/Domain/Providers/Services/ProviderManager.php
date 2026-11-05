<?php

namespace App\Domain\Providers\Services;

use App\Domain\Providers\Contracts\RailwayDataProvider;
use App\Domain\Providers\Data\ProviderLiveStatus;
use App\Domain\Providers\Exceptions\ProviderException;
use App\Domain\Providers\Models\ProviderSyncLog;
use App\Domain\Providers\Models\RailwayProvider;
use App\Domain\Railway\Support\RailwayClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chooses providers by priority, applies a circuit breaker, a daily call budget and provider back-off,
 * records sync logs and caches results.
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
        $available = $this->available();
        // With a real provider configured, "no observation" is an answer: the demo provider never fills in for it
        // (it would replace real data with a timetable projection). The demo is for environments without one.
        $realConfigured = collect($available)->contains(fn ($e) => ! $e['adapter']->isDemo());

        foreach ($available as ['model' => $model, 'adapter' => $adapter]) {
            if ($only !== null && $adapter->key() !== $only) {
                continue;
            }
            if ($realConfigured && $adapter->isDemo() && $only === null) {
                continue;
            }
            if ($this->circuitOpen($model) || $this->paused($adapter)) {
                continue;
            }

            $cacheKey = sprintf('provider:%s:live:%s:%s', $adapter->key(), $trainNumber, $journeyDate->format('Y-m-d'));
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && array_key_exists('status', $cached)) {
                $status = $cached['status'];
            } else {
                if ($this->budgetRemaining($adapter) === 0) {
                    continue;
                }
                $this->countCall($adapter);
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

    /**
     * One request to a provider's wider API (anything but live status), with the same protection as
     * live status: active + configured check, circuit breaker, provider back-off, daily budget and sync log.
     * Caching is up to the caller.
     *
     * @param  string  $endpoint  logged as-is: it must never contain personal data (e.g. a PNR)
     * @return mixed|false the callback result, or false when the provider is unavailable or the call failed
     */
    public function guarded(string $key, string $endpoint, callable $callback): mixed
    {
        foreach ($this->available('api') as ['model' => $model, 'adapter' => $adapter]) {
            if ($adapter->key() !== $key) {
                continue;
            }
            if ($this->circuitOpen($model) || $this->paused($adapter) || $this->budgetRemaining($adapter) === 0) {
                return false;
            }
            $this->countCall($adapter);

            return $this->call($model, $adapter, $endpoint, $callback);
        }

        return false;
    }

    /**
     * Calls left today under the provider's daily budget, or null when it has none.
     */
    public function budgetRemaining(RailwayDataProvider $adapter): ?int
    {
        $budget = (int) config("railverse.providers.{$adapter->key()}.daily_budget", 0);
        if ($budget <= 0) {
            return null;
        }

        return max(0, $budget - (int) Cache::get($this->budgetKey($adapter), 0));
    }

    /** The provider asked us to back off (rate limit or quota exhausted). */
    public function paused(RailwayDataProvider $adapter): bool
    {
        return Cache::has('provider:'.$adapter->key().':paused');
    }

    private function countCall(RailwayDataProvider $adapter): void
    {
        $key = $this->budgetKey($adapter);
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key);
    }

    private function budgetKey(RailwayDataProvider $adapter): string
    {
        return 'provider:'.$adapter->key().':calls:'.RailwayClock::today()->format('Y-m-d');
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
            if ($e->retryAfterSeconds !== null) {
                Cache::put('provider:'.$adapter->key().':paused', true, $e->retryAfterSeconds);
                Log::warning('Railway provider asked to back off', ['provider' => $adapter->key(), 'seconds' => $e->retryAfterSeconds, 'reason' => $e->getMessage()]);
            }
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
