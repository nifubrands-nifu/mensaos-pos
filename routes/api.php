<?php

use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ThemeController;
use App\Http\Controllers\Api\TokenController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 (/api/v1): the phone apps. Same endpoints and rules as the till's /api, but the caller proves who they are
| with `Authorization: Bearer pt_…` (from POST /api/v1/auth/login) instead of a cookie session, so there is no CSRF
| and no session. Phones still need their device token (X-Device-Token) when they are not the main till.
|--------------------------------------------------------------------------
*/
Route::get('ping', fn () => response()->json(['ok' => true, 'api' => 'v1', 'time' => now()->toIso8601String()]));
Route::get('theme', [ThemeController::class, 'show'])->middleware('throttle:120,1');
Route::post('auth/login', [TokenController::class, 'login'])->middleware('throttle:30,1');
Route::post('auth/logout', [TokenController::class, 'logout'])->middleware('auth');

Route::middleware(['auth', 'attendance.active'])->group(function () {
    // Notifications and Web Push (waiter app, and later the owner app)
    Route::get('push/key', [NotificationController::class, 'key']);
    Route::post('push/subscribe', [NotificationController::class, 'subscribe']);
    Route::post('push/unsubscribe', [NotificationController::class, 'unsubscribe']);
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read', [NotificationController::class, 'read']);
});

Route::middleware(['auth', 'attendance.active'])->group(require base_path('routes/pos_authenticated.php'));
