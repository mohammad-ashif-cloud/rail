<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsRailwayFixtures;
use Tests\TestCase;

class AuthAndUserFeaturesTest extends TestCase
{
    use BuildsRailwayFixtures, RefreshDatabase;

    public function test_register_login_me_logout(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Test User', 'email' => 'test@example.test', 'password' => 'weak'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['password']]]);

        $token = $this->postJson('/api/v1/auth/register', ['name' => 'Test User', 'email' => 'test@example.test', 'password' => 'correct-horse-42'])
            ->assertCreated()
            ->assertJsonPath('data.user.email', 'test@example.test')
            ->assertJsonMissingPath('data.user.password')
            ->json('data.token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.name', 'Test User');

        $this->postJson('/api/v1/auth/login', ['email' => 'test@example.test', 'password' => 'wrong-password-1'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');

        $this->postJson('/api/v1/auth/login', ['email' => 'test@example.test', 'password' => 'correct-horse-42'])->assertOk();

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'x'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'x'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_user_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/me/saved-trains')->assertUnauthorized();
        $this->getJson('/api/v1/me/alerts')->assertUnauthorized();
    }

    public function test_saved_trains_crud_is_scoped_to_user(): void
    {
        $this->makeLine('90001');
        $user = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/me/saved-trains', ['train_number' => '90001'])->assertCreated()->assertJsonPath('data.train.train_number', '90001');
        $this->postJson('/api/v1/me/saved-trains', ['train_number' => '90001'])->assertOk();
        $this->postJson('/api/v1/me/saved-trains', ['train_number' => '99999'])->assertStatus(422);
        $this->getJson('/api/v1/me/saved-trains')->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/me/saved-trains')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($user);
        $this->deleteJson('/api/v1/me/saved-trains/90001')->assertNoContent();
        $this->getJson('/api/v1/me/saved-trains')->assertJsonCount(0, 'data');
    }

    public function test_alert_validation_and_creation(): void
    {
        $this->makeLine('90001');
        Sanctum::actingAs($user = User::factory()->create());

        $this->postJson('/api/v1/me/alerts', ['train_number' => '90001', 'alert_type' => 'delay_exceeds'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['threshold_minutes']]]);
        $this->postJson('/api/v1/me/alerts', ['train_number' => '90001', 'alert_type' => 'teleport'])->assertStatus(422);

        $id = $this->postJson('/api/v1/me/alerts', ['train_number' => '90001', 'alert_type' => 'approaching_station', 'station_code' => 'tbbb'])
            ->assertCreated()
            ->assertJsonPath('data.station.code', 'TBBB')
            ->json('data.id');

        Sanctum::actingAs(User::factory()->create());
        $this->deleteJson("/api/v1/me/alerts/{$id}")->assertNotFound();

        Sanctum::actingAs($user);
        $this->deleteJson("/api/v1/me/alerts/{$id}")->assertNoContent();
    }
}
