<?php

use App\Http\Controllers\SaasAdmin\ConnectBrandingPreviewController;
use Illuminate\Support\Facades\Route;

// Loaded inside the established admin.auth (including two-step) web group.
Route::get('/taxnest-connect/branding/{company}', [ConnectBrandingPreviewController::class, 'show'])
    ->whereNumber('company')->name('saas.admin.connect-branding.preview');
Route::put('/taxnest-connect/branding/{company}', [ConnectBrandingPreviewController::class, 'update'])
    ->whereNumber('company')->middleware('throttle:20,1')->name('saas.admin.connect-branding.update');
Route::get('/taxnest-connect/branding/{company}/sample-receipt', [ConnectBrandingPreviewController::class, 'sample'])
    ->whereNumber('company')->name('saas.admin.connect-branding.sample');
Route::put('/taxnest-connect/branding/{company}/sample-receipt', [ConnectBrandingPreviewController::class, 'sampleDraft'])
    ->whereNumber('company')->middleware('throttle:20,1')->name('saas.admin.connect-branding.sample-draft');
Route::post('/taxnest-connect/branding/{company}/reset', [ConnectBrandingPreviewController::class, 'reset'])
    ->whereNumber('company')->middleware('throttle:20,1')->name('saas.admin.connect-branding.reset');
