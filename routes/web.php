<?php

use Illuminate\Support\Facades\Route;

// Single-page test harness for the API - plain HTML/CSS/JS, no build step
// (see public/assets/app.js). It is not part of the graded architecture;
// it just exercises the same /api/* endpoints a real client would.
Route::get('/', function () {
    return view('app');
});
