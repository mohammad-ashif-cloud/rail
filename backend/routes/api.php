<?php

use App\Http\Controllers\Api\V1\Admin\CellImportController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CellLocationController;
use App\Http\Controllers\Api\V1\DisruptionController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Me\AlertController;
use App\Http\Controllers\Api\V1\Me\PushSubscriptionController;
use App\Http\Controllers\Api\V1\Me\SavedTrainController;
use App\Http\Controllers\Api\V1\PnrController;
use App\Http\Controllers\Api\V1\ProviderSearchController;
use App\Http\Controllers\Api\V1\RadarController;
use App\Http\Controllers\Api\V1\RouteController;
use App\Http\Controllers\Api\V1\StationController;
use App\Http\Controllers\Api\V1\TrainController;
use App\Http\Middleware\EnsureCellDataEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:api')->group(function () {
    // Monitors must not be throttled by visitor traffic; nginx still rate-limits it per IP at the edge.
    Route::get('health', HealthController::class)->withoutMiddleware('throttle:api');

    Route::prefix('radar')->controller(RadarController::class)->group(function () {
        Route::get('overview', 'overview');
        Route::get('trains', 'trains');
        Route::get('network', 'network');
    });

    Route::prefix('trains')->controller(TrainController::class)->group(function () {
        Route::get('search', 'search')->middleware('throttle:search');
        Route::get('types', 'types');
        Route::get('{number}', 'show');
        Route::get('{number}/route', 'route');
        Route::get('{number}/live', 'live')->middleware('throttle:live');
        Route::get('{number}/nearby-trains', 'nearby')->middleware('throttle:live');
        // Passengers' opt-in GPS sharing (anonymous, see docs/crowd-positions.md).
        Route::post('{number}/crowd-samples', 'crowdSample')->middleware('throttle:crowd')->withoutMiddleware('throttle:api');
        Route::get('{number}/cells', 'cells');
        // Current provider data (RailRadar), cached server-side; see docs/railway-data-providers.md.
        Route::get('{number}/schedule', 'schedule');
        Route::get('{number}/track', 'track');
        Route::get('{number}/punctuality', 'punctuality');
        Route::get('{number}/coaches', 'coaches');
        Route::get('{number}/disruptions', 'disruptions');
        Route::get('{number}/seats', 'seats')->middleware('throttle:tools');
        Route::get('{number}/fare', 'fare')->middleware('throttle:tools');
    });

    Route::prefix('disruptions')->controller(DisruptionController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('summary', 'summary');
    });

    // POST: the PNR travels in the body, never in a URL that could be logged.
    Route::prefix('pnr')->controller(PnrController::class)->middleware('throttle:pnr')->group(function () {
        Route::post('/', 'status');
        Route::post('prediction', 'prediction');
    });

    Route::get('lookup', ProviderSearchController::class)->middleware('throttle:search');

    Route::prefix('stations')->controller(StationController::class)->group(function () {
        Route::get('search', 'search')->middleware('throttle:search');
        Route::get('nearby', 'nearby')->middleware('throttle:search');
        Route::get('{code}', 'show');
        Route::get('{code}/live', 'live');
    });

    // Static cell locations from imported OpenCelliD exports (docs/opencellid-api.md). Not live connections.
    Route::prefix('cell-locations')->controller(CellLocationController::class)
        ->middleware([EnsureCellDataEnabled::class, 'throttle:cells'])->withoutMiddleware('throttle:api')
        ->group(function () {
            Route::get('/', 'index');
            Route::get('nearby', 'nearby');
            Route::get('statistics', 'statistics');
            Route::get('operators', 'operators');
            Route::get('technologies', 'technologies');
            Route::get('coverage', 'coverage');
            Route::get('regions', 'regions');
            Route::get('{id}', 'show')->whereNumber('id');
        });

    Route::prefix('routes')->controller(RouteController::class)->group(function () {
        Route::get('between', 'between')->middleware('throttle:search');
        Route::get('between/current', 'current')->middleware('throttle:search');
        Route::get('{id}', 'show')->where('id', '[0-9A-Za-z]{4,6}');
    });

    // Public VAPID key for browsers subscribing to alert notifications.
    Route::get('push/config', [PushSubscriptionController::class, 'config']);

    Route::prefix('auth')->controller(AuthController::class)->group(function () {
        Route::post('register', 'register')->middleware('throttle:auth');
        Route::post('login', 'login')->middleware('throttle:auth');
        Route::middleware(['auth:sanctum', 'throttle:user'])->group(function () {
            Route::post('logout', 'logout');
            Route::get('me', 'me');
            // Password re-check, so the login limit applies too.
            Route::post('delete-account', 'deleteAccount')->middleware('throttle:auth');
        });
    });

    Route::prefix('me')->middleware(['auth:sanctum', 'throttle:user'])->group(function () {
        Route::get('saved-trains', [SavedTrainController::class, 'index']);
        Route::post('saved-trains', [SavedTrainController::class, 'store']);
        Route::delete('saved-trains/{number}', [SavedTrainController::class, 'destroy']);
        Route::get('alerts', [AlertController::class, 'index']);
        Route::post('alerts', [AlertController::class, 'store']);
        Route::delete('alerts/{id}', [AlertController::class, 'destroy'])->whereNumber('id');
        Route::get('notifications', [AlertController::class, 'notifications']);
        Route::get('push-subscriptions', [PushSubscriptionController::class, 'index']);
        Route::post('push-subscriptions', [PushSubscriptionController::class, 'store']);
        Route::post('push-subscriptions/remove', [PushSubscriptionController::class, 'remove']);
        Route::post('push-subscriptions/test', [PushSubscriptionController::class, 'test']);
    });

    // Administrators only (users.is_admin, granted with `railverse:admin`).
    Route::prefix('admin')->middleware(['auth:sanctum', 'can:admin', 'throttle:user'])->group(function () {
        Route::get('cell-imports', [CellImportController::class, 'index']);
        Route::get('cell-imports/api-usage', [CellImportController::class, 'apiUsage']);
        Route::get('cell-imports/api-usage/reconciliations', [CellImportController::class, 'reconciliations']);
        Route::post('cell-imports/api-usage/reconciliations', [CellImportController::class, 'storeReconciliation']);
        Route::get('cell-imports/{id}/errors', [CellImportController::class, 'errors'])->whereNumber('id');
    });
});
