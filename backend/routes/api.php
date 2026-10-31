<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Me\AlertController;
use App\Http\Controllers\Api\V1\Me\SavedTrainController;
use App\Http\Controllers\Api\V1\RadarController;
use App\Http\Controllers\Api\V1\RouteController;
use App\Http\Controllers\Api\V1\StationController;
use App\Http\Controllers\Api\V1\TrainController;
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
    });

    Route::prefix('stations')->controller(StationController::class)->group(function () {
        Route::get('search', 'search')->middleware('throttle:search');
        Route::get('{code}', 'show');
        Route::get('{code}/live', 'live');
    });

    Route::prefix('routes')->controller(RouteController::class)->group(function () {
        Route::get('between', 'between')->middleware('throttle:search');
        Route::get('{id}', 'show')->where('id', '[0-9A-Za-z]{4,6}');
    });

    Route::prefix('auth')->controller(AuthController::class)->group(function () {
        Route::post('register', 'register')->middleware('throttle:auth');
        Route::post('login', 'login')->middleware('throttle:auth');
        Route::middleware(['auth:sanctum', 'throttle:user'])->group(function () {
            Route::post('logout', 'logout');
            Route::get('me', 'me');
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
    });
});
