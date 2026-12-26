<?php

use App\Http\Controllers\LabAnalyzerIngestController;
use Illuminate\Support\Facades\Route;

/** V-13 — integration endpoints: machine-authenticated (integration
 *  keys, A-10), throttled, validating, and each scoped to one
 *  defined mapping. These routes are stateless — no session, no
 *  CSRF, no Inertia. */
Route::post('/lab/analyzer-messages', [LabAnalyzerIngestController::class, 'store'])
    ->middleware(['throttle:120,1', 'integration.key:lab_analyzer'])
    ->name('api.lab.analyzer-messages.store');

Route::post('/imaging/pacs-links', [\App\Http\Controllers\ImagingPacsController::class, 'store'])
    ->middleware(['throttle:120,1', 'integration.key:pacs'])
    ->name('api.imaging.pacs-links.store');

Route::post('/payments/callback', [\App\Http\Controllers\PaymentCallbackController::class, 'store'])
    ->middleware(['throttle:120,1', 'integration.key:payment'])
    ->name('api.payments.callback.store');
