<?php

use Illuminate\Support\Facades\Route;
use Modules\Ticketing\Http\Controllers\Admin\AdminController;

// Registered by TicketingServiceProvider::boot() under the "web" middleware
// group + "admin.basic" (HTTP Basic Auth, admin/admin by default - see
// app/Http/Middleware/EnsureBasicAdminAuth.php). Operator-only, not part of
// the Sanctum-authenticated customer-facing API.

Route::get('/', [AdminController::class, 'dashboard'])->name('ticketing.admin.dashboard');
Route::get('/orders', [AdminController::class, 'orders'])->name('ticketing.admin.orders');
Route::post('/orders/{order}/cancel', [AdminController::class, 'cancel'])->name('ticketing.admin.orders.cancel');
Route::post('/orders/{order}/resend-fiscalization', [AdminController::class, 'resendFiscalization'])->name('ticketing.admin.orders.resend');
Route::get('/logs', [AdminController::class, 'logs'])->name('ticketing.admin.logs');
