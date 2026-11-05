<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

        $token = $this->postJson('/api/v1/auth/register', ['name' => 'Test User', 'email' => 'test@example.test', 'password' => 'correct-horse-42', 'adult' => true])
            ->assertCreated()
            ->assertJsonPath('data.user.email', 'test@example.test')
            ->assertJsonMissingPath('data.user.password')
            ->json('data.token');
        // The adult confirmation is recorded with its time, as evidence of what was confirmed.
        $this->assertNotNull(User::query()->where('email', 'test@example.test')->sole()->adult_confirmed_at);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.name', 'Test User');

        $this->postJson('/api/v1/auth/login', ['email' => 'test@example.test', 'password' => 'wrong-password-1'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');

        $this->postJson('/api/v1/auth/login', ['email' => 'test@example.test', 'password' => 'correct-horse-42'])->assertOk();

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_registration_requires_confirming_18_or_older(): void
    {
        $user = ['name' => 'Test User', 'email' => 'test@example.test', 'password' => 'correct-horse-42'];
        foreach ([[], ['adult' => false], ['adult' => 'no']] as $answer) {
            $this->postJson('/api/v1/auth/register', [...$user, ...$answer])
                ->assertStatus(422)
                ->assertJsonPath('error.details.adult.0', 'You must be 18 or older to create an account.');
        }
        $this->assertSame(0, User::query()->count());
    }

    public function test_deleting_the_account_erases_everything_linked_to_it(): void
    {
        $this->makeLine('90001');
        $token = $this->postJson('/api/v1/auth/register', ['name' => 'Test User', 'email' => 'test@example.test', 'password' => 'correct-horse-42', 'adult' => true])
            ->json('data.token');
        $other = User::factory()->create();
        $this->withToken($token)->postJson('/api/v1/me/saved-trains', ['train_number' => '90001'])->assertCreated();
        $this->withToken($token)->postJson('/api/v1/me/alerts', ['train_number' => '90001', 'alert_type' => 'cancelled'])->assertCreated();
        $this->withToken($token)->postJson('/api/v1/me/push-subscriptions', [
            'endpoint' => 'https://push.example.test/send/abc', 'keys' => ['p256dh' => 'BTestKey', 'auth' => 'TestAuth'], 'content_encoding' => 'aes128gcm',
        ])->assertSuccessful();
        $user = User::query()->where('email', 'test@example.test')->sole();
        foreach ([$user, $other] as $owner) {
            $owner->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'test', 'data' => ['message' => 'Test']]);
        }
        DB::table('password_reset_tokens')->insert(['email' => 'test@example.test', 'token' => 'test', 'created_at' => now()]);

        $this->withToken($token)->postJson('/api/v1/auth/delete-account', [])->assertStatus(422);
        $this->withToken($token)->postJson('/api/v1/auth/delete-account', ['password' => 'wrong-password-1'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['password']]]);
        $this->assertModelExists($user);

        $this->withToken($token)->postJson('/api/v1/auth/delete-account', ['password' => 'correct-horse-42', 'adult' => true])->assertNoContent();

        $this->assertModelMissing($user);
        foreach (['saved_trains', 'alerts', 'push_subscriptions', 'personal_access_tokens', 'password_reset_tokens'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $user->id)->count());
        // Other users keep their data.
        $this->assertSame(1, $other->notifications()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_old_notifications_are_pruned_daily(): void
    {
        $user = User::factory()->create();
        $notify = fn (string $age) => $user->notifications()->create([
            'id' => (string) Str::uuid(), 'type' => 'test', 'data' => ['message' => 'Test'], 'created_at' => now()->sub($age),
        ]);
        $notify('91 days');
        $recent = $notify('89 days');

        $this->artisan('schedule:test', ['--name' => 'railverse:prune'])->assertSuccessful();

        $this->assertSame([$recent->id], $user->notifications()->pluck('id')->all());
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
