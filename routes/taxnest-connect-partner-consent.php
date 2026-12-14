<?php

use App\Http\Controllers\Franchise\ConnectPartnerConsentController;
use Illuminate\Support\Facades\Route;

Route::prefix('settings/connect-partner')->name('fbrpos.connect-partner.')->group(function () {
    Route::get('/', [ConnectPartnerConsentController::class, 'index'])->name('consent');
    Route::post('/branches/{branchId}/share', [ConnectPartnerConsentController::class, 'share'])
        ->whereNumber('branchId')->middleware('throttle:10,1')->name('share');
    Route::post('/branches/{branchId}/revoke', [ConnectPartnerConsentController::class, 'revoke'])
        ->whereNumber('branchId')->middleware('throttle:10,1')->name('revoke');
});
