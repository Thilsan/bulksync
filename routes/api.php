<?php

use App\Http\Controllers\GoogleAdsIngestController;
use Illuminate\Support\Facades\Route;

/*
 * Machine-to-machine endpoints. No session, no CSRF: each checks its own
 * shared secret instead.
 */
Route::post('/google-ads/ingest', GoogleAdsIngestController::class)->name('api.google-ads.ingest');
