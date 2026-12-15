<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\EventController;
use Modules\Ticketing\Http\Controllers\OrderController;

// Registered under the "api" middleware group + "/api" prefix by
// TicketingServiceProvider::boot(), mirroring how routes/api.php is wired
// for the core. Lives entirely inside the module - the core never
// references these routes.

// Browsing events is public - anyone can see what's on sale without an
// account, same as any real ticketing site. This is a module-level choice,
// not a change to the core's "API requires login" rule: the core itself
// (routes/api.php) is untouched and every core endpoint still requires
// auth:sanctum. Buying, managing events, and everything order-related
// still requires login.
Route::get('events', [EventController::class, 'index']);
Route::get('events/{event}', [EventController::class, 'show']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('events', [EventController::class, 'store']);
    Route::post('events/{event}/purchase', [OrderController::class, 'purchase']);

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
});
