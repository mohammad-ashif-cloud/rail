<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'service' => 'RailVerse 3D API',
    'api' => url('/api/v1'),
    'health' => url('/api/v1/health'),
]));
