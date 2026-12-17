<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\EventController;
use Modules\Ticketing\Http\Controllers\OrderController;
use Modules\Ticketing\Http\Controllers\TicketController;

// Registered under the "api" middleware group + "/api" prefix by
// TicketingServiceProvider::boot(), mirroring how routes/api.php is wired
// for the core. Lives entirely inside the module - the core never
// references these routes.

// Browsing events, buying as a guest, viewing a single order (by its
// owner or a correct guest_token - checked inside OrderController::show),
// and a ticket's barcode image are all public. This is a module-level
// choice, not a change to the core's "API requires login" rule: the core
// itself (routes/api.php) is untouched and every core endpoint still
// requires auth:sanctum. The "my orders" list and scanning a ticket at the
// door still require login (the latter as an operator, via admin.basic -
// see below). Creating an event is deliberately not part of this API at
// all: it's a Master-only action in the admin panel (routes/admin.php).
Route::get('events', [EventController::class, 'index']);
Route::get('events/{event}', [EventController::class, 'show']);
Route::get('orders/{order}', [OrderController::class, 'show']);
Route::get('tickets/{ticket:code}/barcode', [TicketController::class, 'barcode']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('orders', [OrderController::class, 'index']);
});

// Payment attempts get their own log file (see App\Http\Middleware\LogApiRequests).
Route::group(['log_channel' => 'payments'], function () {
    Route::post('events/{event}/purchase-guest', [OrderController::class, 'purchaseAsGuest']);
    Route::post('events/{event}/purchase', [OrderController::class, 'purchase'])->middleware('auth:sanctum');
});

// Door check-in - an operator action, not a customer one, so it's gated
// the same way as the rest of the admin surface (HTTP Basic Auth) rather
// than Sanctum, and needs the same "role:operator" minimum as acting on an
// order - a Support account can look at things, not check people in.
Route::middleware(['admin.basic', 'role:operator'])->post('tickets/{ticket:code}/scan', [TicketController::class, 'scan']);
