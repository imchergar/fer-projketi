<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\Admin\AdminController;

// Registered by TicketingServiceProvider::boot() under the "web" middleware
// group + "admin.basic" (HTTP Basic Auth against a real CRM user, role
// "support" or above - see app/Http/Middleware/EnsureBasicAdminAuth.php).
// Operator-only, not part of the Sanctum-authenticated customer-facing API.
//
// Viewing (dashboard, orders list, logs) only needs that Support-level
// baseline. Acting on an order - cancelling it, or resending it to
// fiscalization - is strictly more powerful, so those two additionally
// require "role:operator" (see App\Http\Middleware\EnsureMinimumRole):
// a Support account can look, an Operator (or Master) can also touch.
// Creating an event changes what is on sale, so that is Master-only.
Route::get('/', [AdminController::class, 'dashboard'])->name('ticketing.admin.dashboard');
Route::get('/orders', [AdminController::class, 'orders'])->name('ticketing.admin.orders');
Route::get('/logs', [AdminController::class, 'logs'])->name('ticketing.admin.logs');

Route::middleware('role:operator')->group(function () {
    Route::post('/orders/{order}/cancel', [AdminController::class, 'cancel'])->name('ticketing.admin.orders.cancel');
    Route::post('/orders/{order}/resend-fiscalization', [AdminController::class, 'resendFiscalization'])->name('ticketing.admin.orders.resend');
});

Route::middleware('role:master')->group(function () {
    Route::post('/events', [AdminController::class, 'storeEvent'])->name('ticketing.admin.events.store');
});
