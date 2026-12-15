<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\EventController;
use Modules\Ticketing\Http\Controllers\OrderController;

// Registered under the "api" middleware group + "/api" prefix by
// TicketingServiceProvider::boot(), mirroring how routes/api.php is wired
// for the core. Lives entirely inside the module - the core never
// references these routes.

// Browsing events, buying as a guest, and viewing a single order (by its
// owner or a correct guest_token - checked inside OrderController::show)
// are all public. This is a module-level choice, not a change to the
// core's "API requires login" rule: the core itself (routes/api.php) is
// untouched and every core endpoint still requires auth:sanctum. Managing
// events and the "my orders" list still require login.
Route::get('events', [EventController::class, 'index']);
Route::get('events/{event}', [EventController::class, 'show']);
Route::post('events/{event}/purchase-guest', [OrderController::class, 'purchaseAsGuest']);
Route::get('orders/{order}', [OrderController::class, 'show']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('events', [EventController::class, 'store']);
    Route::post('events/{event}/purchase', [OrderController::class, 'purchase']);

    Route::get('orders', [OrderController::class, 'index']);
});
