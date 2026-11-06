<?php

namespace App\Providers;

use App\Domain\Alerts\Push\PushGateway;
use App\Domain\Alerts\Push\WebPushGateway;
use App\Domain\Providers\Adapters\DemoProvider;
use App\Domain\Providers\Adapters\RailRadarProvider;
use App\Domain\Providers\Services\ProviderManager;
use App\Http\VisitorKey;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProviderManager::class, fn ($app) => new ProviderManager([
            $app->make(RailRadarProvider::class),
            $app->make(DemoProvider::class),
        ]));
        $this->app->singleton(PushGateway::class, WebPushGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Route::pattern('number', '[0-9A-Za-z]{4,6}');
        Route::pattern('code', '[A-Za-z0-9]{1,8}');

        $this->configureRateLimits();

        // Read-only access to dataset import status; granted per user with `railverse:admin`.
        Gate::define('admin', fn (User $user) => $user->is_admin === true);
    }

    /**
     * One bucket per policy and visitor (verified IP, see VisitorKey) or signed-in user.
     * Policy and reasoning: docs/api.md "Rate limits".
     */
    private function configureRateLimits(): void
    {
        $max = fn (string $policy): int => (int) config("railverse.rate_limits.{$policy}");

        // Public read-only data, search and time-dependent data: per visitor. Next.js cache
        // fills (no visitor IP) share one higher ceiling instead of a visitor bucket.
        $perVisitor = fn (string $policy) => fn (Request $request) => VisitorKey::isFrontendCacheFill($request)
            ? Limit::perMinute($max('frontend_cache_fill'))->by(VisitorKey::FRONTEND_CACHE_FILL)
            : Limit::perMinute($max($policy))->by(VisitorKey::for($request));

        RateLimiter::for('api', $perVisitor('public'));
        RateLimiter::for('search', $perVisitor('search'));
        RateLimiter::for('live', $perVisitor('live'));
        // Cell locations: panning the map refetches the viewport, so a separate, higher bucket.
        RateLimiter::for('cells', $perVisitor('cells'));
        // Passenger tools spend provider quota on every new query: stricter, and never shared by cache fills.
        RateLimiter::for('tools', fn (Request $request) => Limit::perMinute($max('tools'))->by('tools:'.VisitorKey::for($request)));
        RateLimiter::for('pnr', fn (Request $request) => Limit::perMinute($max('pnr'))->by('pnr:'.VisitorKey::for($request)));

        // Anonymous passenger position sharing: per visitor, never shared with cache fills.
        RateLimiter::for('crowd', fn (Request $request) => Limit::perMinute($max('crowd'))->by('crowd:'.VisitorKey::for($request)));

        // Signed-in features: per user, applied after auth:sanctum so the user is resolved.
        RateLimiter::for('user', fn (Request $request) => Limit::perMinute($max('user'))->by('user:'.$request->user()?->getAuthIdentifier()));

        // Login/registration brute force: per visitor, and per account + visitor.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute($max('auth_per_ip'))->by(VisitorKey::for($request)),
            Limit::perMinute($max('auth_per_account'))->by(strtolower((string) $request->input('email')).'|'.VisitorKey::for($request)),
        ]);
    }
}
