<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Login must not reveal whether an email has an account: not through the status, the body, or (as far as practical)
 * the response time. Timing is not measured here (too noisy for CI); the tests check that the same hashing work is
 * done for an unknown email as for a wrong password.
 */
class LoginEnumerationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-42';

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['name' => 'Test User', 'email' => 'test-user@example.test', 'password' => self::PASSWORD]);
    }

    /** Wraps the real hasher, recording the hashes passed to check(). */
    private function recordingHasher(): object
    {
        $hasher = new class(Hash::getFacadeRoot()) implements Hasher
        {
            /** @var list<string> */
            public array $checked = [];

            public bool $forceMatch = false;

            public function __construct(private readonly Hasher $real) {}

            public function info($hashedValue): array
            {
                return $this->real->info($hashedValue);
            }

            public function make($value, array $options = []): string
            {
                return $this->real->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = []): bool
            {
                $this->checked[] = $hashedValue;

                return $this->forceMatch || $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = []): bool
            {
                return $this->real->needsRehash($hashedValue, $options);
            }
        };
        Hash::swap($hasher);

        return $hasher;
    }

    private function login(string $email, string $password): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_unknown_email_and_wrong_password_get_identical_responses(): void
    {
        $unknown = $this->login('test-nobody@example.test', 'wrong-password-1')->assertStatus(422);
        $wrong = $this->login('test-user@example.test', 'wrong-password-1')->assertStatus(422);

        $this->assertSame($wrong->json(), $unknown->json());
        $this->assertSame('These credentials do not match our records.', $unknown->json('error.details.email.0'));
        $this->assertStringNotContainsString('wrong-password-1', $unknown->getContent());
    }

    public function test_unknown_email_still_verifies_a_password_hash_with_the_current_configuration(): void
    {
        $hasher = $this->recordingHasher();

        $this->login('test-nobody@example.test', 'wrong-password-1')->assertStatus(422);

        $this->assertCount(1, $hasher->checked, 'exactly one password verification');
        $dummy = $hasher->checked[0];
        $this->assertSame($dummy, Cache::get(AuthController::DUMMY_HASH_CACHE_KEY));
        $this->assertFalse(Hash::needsRehash($dummy));
        // Same algorithm and cost as a real account's hash.
        $real = User::query()->where('email', 'test-user@example.test')->value('password');
        $this->assertSame(Hash::info($real), Hash::info($dummy));
    }

    public function test_dummy_hash_is_reused_and_remade_when_the_hashing_cost_changes(): void
    {
        $this->login('test-nobody@example.test', 'x')->assertStatus(422);
        $first = Cache::get(AuthController::DUMMY_HASH_CACHE_KEY);
        $this->login('test-nobody-2@example.test', 'x')->assertStatus(422);
        $this->assertSame($first, Cache::get(AuthController::DUMMY_HASH_CACHE_KEY), 'reused, not made per request');

        // A hash from an older cost configuration is replaced.
        $stale = Hash::make('anything', ['rounds' => 5]);
        $this->assertTrue(Hash::needsRehash($stale));
        Cache::forever(AuthController::DUMMY_HASH_CACHE_KEY, $stale);

        $this->login('test-nobody@example.test', 'x')->assertStatus(422);
        $fresh = Cache::get(AuthController::DUMMY_HASH_CACHE_KEY);
        $this->assertNotSame($stale, $fresh);
        $this->assertFalse(Hash::needsRehash($fresh));
    }

    public function test_the_dummy_hash_never_signs_anyone_in(): void
    {
        // Even if the submitted password matched the dummy hash, an unknown email must fail.
        $this->recordingHasher()->forceMatch = true;

        $this->login('test-nobody@example.test', 'anything')->assertStatus(422);
    }

    public function test_correct_credentials_still_sign_in(): void
    {
        $this->login('test-user@example.test', self::PASSWORD)
            ->assertOk()
            ->assertJsonPath('data.user.email', 'test-user@example.test')
            ->assertJsonStructure(['data' => ['token', 'expires_at']]);
    }

    public function test_unknown_emails_still_count_towards_the_login_rate_limit(): void
    {
        $max = (int) config('railverse.rate_limits.auth_per_account');
        for ($i = 0; $i < $max; $i++) {
            $this->login('test-nobody@example.test', 'wrong-password-1')->assertStatus(422);
        }

        $this->login('test-nobody@example.test', 'wrong-password-1')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    }
}
