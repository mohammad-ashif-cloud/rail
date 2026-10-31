<?php

namespace Tests\Feature;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class HealthAndErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_ok_with_checks(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_health_cache_probe_is_not_disturbed_by_a_concurrent_probe(): void
    {
        // Simulate another request writing the old shared probe key right after this probe writes.
        $interfered = false;
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$interfered) {
            if (! $interfered && str_starts_with($event->key, 'health:ping')) {
                $interfered = true;
                Cache::put('health:ping', 'other-request', 10);
            }
        });

        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('checks.cache.status', 'ok');
        $this->assertTrue($interfered);
    }

    public function test_unknown_route_returns_json_error_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_route_pattern_rejects_malformed_train_number(): void
    {
        $this->getJson('/api/v1/trains/12;drop')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_cors_allows_only_configured_origin(): void
    {
        $this->getJson('/api/v1/health', ['Origin' => 'http://localhost:3000'])
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');

        $response = $this->getJson('/api/v1/health', ['Origin' => 'https://evil.example']);
        $this->assertNotSame('https://evil.example', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
