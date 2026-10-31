<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Visitor identity and rate-limit policies. The server variables mirror what nginx sends:
 * REMOTE_ADDR is the client address nginx decided on, RAILVERSE_FRONTEND_PEER is set only on
 * the internal listener used by the Next.js server (see App\Http\VisitorKey).
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const VISITOR_A = '203.0.113.10';

    private const VISITOR_B = '198.51.100.20';

    private const FRONTEND = '172.20.0.5';

    protected function setUp(): void
    {
        parent::setUp();

        config(['railverse.rate_limits' => [
            'public' => 6,
            'search' => 3,
            'live' => 3,
            'user' => 4,
            'auth_per_ip' => 4,
            'auth_per_account' => 2,
            'frontend_cache_fill' => 12,
        ]]);
    }

    private function search(string $remoteAddr, array $server = [], array $headers = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr, ...$server])
            ->getJson('/api/v1/trains/search?q=test', $headers);
    }

    /** Request from the Next.js server that forwarded a visitor IP (nginx realip set REMOTE_ADDR). */
    private function viaFrontend(string $visitor): TestResponse
    {
        return $this->search($visitor, ['RAILVERSE_FRONTEND_PEER' => self::FRONTEND]);
    }

    private function exhaust(callable $request, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $request()->assertOk();
        }
    }

    public function test_visitors_with_different_ips_have_independent_limits(): void
    {
        $this->exhaust(fn () => $this->search(self::VISITOR_A), 3);
        $this->search(self::VISITOR_A)->assertStatus(429);

        $this->search(self::VISITOR_B)->assertOk()->assertHeader('X-RateLimit-Remaining', '2');
    }

    public function test_repeated_requests_from_one_visitor_get_429_with_error_envelope(): void
    {
        $this->exhaust(fn () => $this->search(self::VISITOR_A), 3);

        $this->search(self::VISITOR_A)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_spoofed_forwarded_headers_cannot_bypass_limits(): void
    {
        // From a public address and from a private one (e.g. a container gateway): no proxy is trusted.
        foreach ([self::VISITOR_A, '172.18.0.1'] as $peer) {
            for ($i = 1; $i <= 4; $i++) {
                $response = $this->search($peer, [], [
                    'X-Forwarded-For' => "192.0.2.{$i}",
                    'X-Real-IP' => "192.0.2.{$i}",
                    'Forwarded' => "for=192.0.2.{$i}",
                ]);
                $i <= 3 ? $response->assertOk() : $response->assertStatus(429);
            }
        }
    }

    public function test_frontend_peer_cannot_be_injected_as_an_http_header(): void
    {
        // Only nginx can set the RAILVERSE_FRONTEND_PEER server variable; a header becomes HTTP_*.
        $header = ['Railverse-Frontend-Peer' => self::VISITOR_A];
        $this->exhaust(fn () => $this->search(self::VISITOR_A, [], $header), 3);
        $this->search(self::VISITOR_A, [], $header)->assertStatus(429);
    }

    public function test_direct_requests_from_a_private_address_use_their_own_bucket(): void
    {
        // Without the frontend server variable a private client address is an ordinary visitor.
        $this->exhaust(fn () => $this->search(self::FRONTEND), 3);
        $this->search(self::FRONTEND)->assertStatus(429);
    }

    public function test_server_rendered_requests_are_limited_per_forwarded_visitor(): void
    {
        // Regression: all Next.js server requests used to share the frontend container's bucket.
        $this->exhaust(fn () => $this->viaFrontend(self::VISITOR_A), 3);
        $this->viaFrontend(self::VISITOR_A)->assertStatus(429);

        $this->viaFrontend(self::VISITOR_B)->assertOk();
        // The same visitor calling the API directly from the browser shares their own bucket.
        $this->search(self::VISITOR_A)->assertStatus(429);
    }

    public function test_frontend_cache_fills_use_a_separate_shared_ceiling(): void
    {
        // REMOTE_ADDR equals the frontend peer: Next.js forwarded no visitor (a `use cache` fill).
        $fill = fn () => $this->search(self::FRONTEND, ['RAILVERSE_FRONTEND_PEER' => self::FRONTEND]);
        $this->exhaust($fill, 12);
        $fill()->assertStatus(429);

        $this->viaFrontend(self::VISITOR_A)->assertOk()->assertHeader('X-RateLimit-Remaining', '2');
    }

    public function test_login_is_limited_per_account_and_per_visitor(): void
    {
        $login = fn (string $ip, string $email) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'wrong-password-1']);

        $login(self::VISITOR_A, 'test-a@example.test')->assertStatus(422);
        $login(self::VISITOR_A, 'test-a@example.test')->assertStatus(422);
        $login(self::VISITOR_A, 'test-a@example.test')->assertStatus(429);

        // Rejected attempts are not counted, so two more accounts fit in the per-visitor limit of 4.
        $login(self::VISITOR_A, 'test-b@example.test')->assertStatus(422);
        $login(self::VISITOR_A, 'test-c@example.test')->assertStatus(422);
        $login(self::VISITOR_A, 'test-d@example.test')->assertStatus(429);

        $login(self::VISITOR_B, 'test-a@example.test')->assertStatus(422);
    }

    public function test_login_limits_cannot_be_bypassed_with_forwarded_headers(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])
                ->postJson('/api/v1/auth/login', ['email' => "test-{$i}@example.test", 'password' => 'wrong-password-1'], [
                    'X-Forwarded-For' => "192.0.2.{$i}",
                ]);
            $i <= 4 ? $response->assertStatus(422) : $response->assertStatus(429);
        }
    }

    public function test_user_limits_are_isolated_per_user(): void
    {
        config(['railverse.rate_limits.public' => 100]);
        [$first, $second] = User::factory()->count(2)->create();

        Sanctum::actingAs($first);
        $this->exhaust(fn () => $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/me/saved-trains'), 4);
        $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/me/saved-trains')->assertStatus(429);

        // Same IP, different user: own bucket.
        Sanctum::actingAs($second);
        $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/me/saved-trains')->assertOk();
    }

    public function test_health_is_not_affected_by_exhausted_visitor_limits(): void
    {
        $this->exhaust(fn () => $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/trains/types'), 6);
        $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/trains/types')->assertStatus(429);

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_A])->getJson('/api/v1/health')
                ->assertOk()
                ->assertHeaderMissing('X-RateLimit-Limit');
        }
    }

    public function test_default_policies_are_not_overly_restrictive(): void
    {
        $defaults = require base_path('config/railverse.php');

        $this->assertGreaterThanOrEqual(120, $defaults['rate_limits']['public']);
        $this->assertGreaterThanOrEqual(60, $defaults['rate_limits']['search']);
        $this->assertGreaterThan($defaults['rate_limits']['public'], $defaults['rate_limits']['frontend_cache_fill']);
        $this->assertLessThanOrEqual(10, $defaults['rate_limits']['auth_per_ip']);
        $this->assertLessThanOrEqual(5, $defaults['rate_limits']['auth_per_account']);
    }
}
