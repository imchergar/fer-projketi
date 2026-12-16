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
    // UserController::store()/destroy() and App\Enums\UserRole. Pulled out
    // of apiResource() so only these two actions get the extra role check;
    // viewing/editing stay available to any authenticated user, same as
    // before. destroy() additionally refuses to remove the last Master -
    // without that, a Master could delete themselves (or another Master
    // could delete every other one) and lock the whole CRM out of ever
    // creating or promoting anyone again, with no way back in short of a
    // direct database edit.
    Route::apiResource('users', UserController::class)->except(['store', 'destroy']);
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('role:master')
        ->name('users.store');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])
        ->middleware('role:master')
        ->name('users.destroy');
});
