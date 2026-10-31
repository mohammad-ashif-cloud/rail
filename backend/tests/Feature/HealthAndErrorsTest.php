<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
