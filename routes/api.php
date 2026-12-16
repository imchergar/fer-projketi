<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// --- Core (CRM) routes only. ---------------------------------------------
// Module routes (e.g. Ticketing) are registered by each module's own
// service provider - they never appear in this file. That's the whole
// point of the exercise: this file can be read top to bottom and it will
// never mention a module that doesn't exist in a given deployment.

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Creating a new CRM user (as opposed to someone self-registering via
    // POST /register) is a Master-only action - see UserController::store()
    // and App\Enums\UserRole. Pulled out of apiResource() so only this one
    // action gets the extra role check; viewing/editing/removing stay
    // available to any authenticated user, same as before.
    Route::apiResource('users', UserController::class)->except(['store']);
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('role:master')
        ->name('users.store');
});
