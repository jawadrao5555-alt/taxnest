<?php

use App\Http\Controllers\ConnectDeveloperPortalController;
use App\Http\Controllers\ConnectDeveloperReadinessController;
use App\Http\Middleware\ConnectDeveloperPreview;
use Illuminate\Support\Facades\Route;

Route::middleware(ConnectDeveloperPreview::class)->group(function (): void {
    Route::get('/connect/developer', ConnectDeveloperPortalController::class)
        ->name('connect.developer.index');
    Route::get('/connect/developer/examples/{example}', [ConnectDeveloperPortalController::class, 'download'])
        ->name('connect.developer.examples.download');
    Route::get('/connect/developer/lab-sandbox', ConnectDeveloperReadinessController::class)
        ->middleware('health.auth')->name('connect.developer.lab-sandbox');
    Route::post('/connect/developer/lab-sandbox/original', [ConnectDeveloperReadinessController::class, 'lookup'])
        ->middleware(['health.auth', 'throttle:30,1,connect-owner-original'])->name('connect.developer.lab-sandbox.original');
});
