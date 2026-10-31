<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'cache' => $this->check(function () {
                $token = bin2hex(random_bytes(4));
                Cache::put('health:ping', $token, 10);

                return Cache::get('health:ping') === $token ?: throw new \RuntimeException('cache mismatch');
            }),
        ];

        $healthy = ! in_array('fail', array_column($checks, 'status'), true);

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'railverse-api',
            'version' => 'v1',
            'environment' => app()->environment(),
            'time' => now()->toIso8601String(),
            'checks' => $checks,
        ], $healthy ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    /**
     * @return array{status: string, latency_ms: int}
     */
    private function check(callable $probe): array
    {
        $start = hrtime(true);
        try {
            $probe();
            $status = 'ok';
        } catch (Throwable) {
            $status = 'fail';
        }

        return ['status' => $status, 'latency_ms' => (int) round((hrtime(true) - $start) / 1_000_000)];
    }
}
