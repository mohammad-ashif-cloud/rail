<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Token authentication. The Next.js server stores the token in an httpOnly cookie,
 * so it is never exposed to browser JavaScript.
 */
class AuthController extends Controller
{
    private const TOKEN_TTL_DAYS = 30;

    public const DUMMY_HASH_CACHE_KEY = 'auth:dummy-password-hash';

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = (new User($request->safe()->only(['name', 'email', 'password'])))->forceFill(['adult_confirmed_at' => now()]);
        $user->save();

        return $this->tokenResponse($user, $request->validated('device_name'), 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->validated('email'))->first();

        // Always run one password verification, against a dummy hash when the account does not exist, so an unknown
        // email is not answered measurably faster than a wrong password. Both failures get the same 422 and message.
        $valid = Hash::check($request->validated('password'), $user?->password ?? $this->dummyPasswordHash());

        if (! $user || ! $valid) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        return $this->tokenResponse($user, $request->validated('device_name'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(null, 204);
    }

    /**
     * Deletes the account and everything linked to it (DPDP right to erasure; docs/privacy-policy-draft.md). The password
     * is asked again so a borrowed, signed-in browser cannot do it. Saved trains, alerts and push subscriptions go with
     * the user (foreign keys cascade); notifications and tokens are polymorphic, so they are deleted here.
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        /** @var User $user */
        $user = $request->user();
        if (! Hash::check($request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }

        DB::transaction(function () use ($user) {
            $user->notifications()->delete();
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            $user->delete();
        });

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->userPayload($request->user())]);
    }

    private function tokenResponse(User $user, ?string $device, int $status = 200): JsonResponse
    {
        $expires = now()->addDays(self::TOKEN_TTL_DAYS);
        $token = $user->createToken($device ?: 'web', ['*'], $expires);

        return response()->json([
            'data' => [
                'user' => $this->userPayload($user),
                'token' => $token->plainTextToken,
                'expires_at' => $expires->toIso8601String(),
            ],
        ], $status)->header('Cache-Control', 'no-store');
    }

    /**
     * A hash of a random password, made with the current hashing driver and cost (so verifying it costs the same as
     * a real account's). Cached, because making it on every request would cost an extra hash and add its own timing
     * signal; remade when the hashing configuration changes.
     *
     * Limitations: the database lookup for an existing email, and accounts whose stored hash uses an older cost, can
     * still make response times differ slightly. This narrows the timing gap; it is not constant-time.
     */
    private function dummyPasswordHash(): string
    {
        $hash = Cache::get(self::DUMMY_HASH_CACHE_KEY);
        if (! is_string($hash) || Hash::needsRehash($hash)) {
            $hash = Hash::make(Str::random(64));
            Cache::forever(self::DUMMY_HASH_CACHE_KEY, $hash);
        }

        return $hash;
    }

    /** @return array<string, mixed> */
    private function userPayload(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }
}
