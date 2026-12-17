<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// --- Core (CRM) routes only. ---------------------------------------------
// Module routes (e.g. Ticketing) are registered by each module's own
// service provider - they never appear in this file. That's the whole
// point of the exercise: this file can be read top to bottom and it will
// never mention a module that doesn't exist in a given deployment.

// Rate-limited (RateLimiter::for('login'/'register'), see AppServiceProvider)
// - unauthenticated, publicly-reachable endpoints are exactly where
// brute-force/credential-stuffing and spam-account creation happen.
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Creating or deleting a CRM user are Master-only actions - see
    // UserController::store()/destroy() and App\Enums\UserRole. destroy()
    // additionally refuses to remove the last Master - without that, a
    // Master could delete themselves (or another Master could delete
    // every other one) and lock the whole CRM out of ever creating or
    // promoting anyone again, with no way back in short of a direct
    // database edit.
    //
    // Browsing/searching the full user list is a Support+ action too -
    // nothing a plain customer has a legitimate reason to do, and it was
    // only ever exposed for the admin-style "Users" tab in the UI (now
    // hidden from plain customers there as well). Viewing a single user's
    // profile stays open to any authenticated user, but only their own -
    // UserController::show() checks that itself, since "my own record"
    // isn't expressible as a route-level role check.
    Route::apiResource('users', UserController::class)->except(['store', 'destroy', 'index']);
    Route::get('/users', [UserController::class, 'index'])
        ->middleware('role:support')
        ->name('users.index');
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('role:master')
        ->name('users.store');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])
        ->middleware('role:master')
        ->name('users.destroy');
});
