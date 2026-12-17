<?php

use Illuminate\Support\Facades\Route;

// Single-page test harness for the API - plain HTML/CSS/JS, no build step
// (see public/assets/app.js). It is not part of the service architecture;
// it just exercises the same /api/* endpoints a real client would.
//
// /placanje/* are real, separately-navigable pages (not a modal) so the
// payment step mirrors how a real redirect-based gateway (Stripe Checkout,
// WSPay, CorvusPay) works: send the browser to a dedicated payment page,
// then redirect it to a "done" or "cancelled" page depending on outcome.
// All four routes serve the same shell; public/assets/app.js decides what
// to render from the URL (see router() in app.js).
Route::get('/', fn () => view('app'));
Route::get('/placanje', fn () => view('app'));
Route::get('/placanje/uspjeh', fn () => view('app'));
Route::get('/placanje/otkazano', fn () => view('app'));
