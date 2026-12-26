<?php

use App\Http\Controllers\FeedController;
use Illuminate\Support\Facades\Route;

// Loaded without the "web" middleware group (see bootstrap/app.php): there are
// no sessions or cookies, so no APP_KEY is needed.
Route::get('/fuel_prices_data.json', [FeedController::class, 'feed']);
Route::get('/feed.json', [FeedController::class, 'feed']);
Route::get('/', [FeedController::class, 'health']);
Route::get('/healthz', [FeedController::class, 'health']);
Route::get('/status', [FeedController::class, 'health']);
