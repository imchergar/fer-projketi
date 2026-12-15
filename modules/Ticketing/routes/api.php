<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\EventController;
use Modules\Ticketing\Http\Controllers\OrderController;

// Registered under the "api" middleware group + "/api" prefix by
// TicketingServiceProvider::boot(), mirroring how routes/api.php is wired
// for the core. Lives entirely inside the module - the core never
// references these routes.

Route::middleware('auth:sanctum')->group(function () {
    Route::get('events', [EventController::class, 'index']);
    Route::post('events', [EventController::class, 'store']);
    Route::get('events/{event}', [EventController::class, 'show']);
    Route::post('events/{event}/purchase', [OrderController::class, 'purchase']);

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
});
