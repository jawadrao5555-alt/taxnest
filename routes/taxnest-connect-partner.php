<?php

use App\Http\Controllers\Franchise\ConnectPartnerController;
use Illuminate\Support\Facades\Route;

Route::prefix('connect')->name('franchise.connect.')->group(function () {
    Route::get('/customers', [ConnectPartnerController::class, 'index'])->name('customers');
    Route::get('/customers/{companyId}', [ConnectPartnerController::class, 'show'])
        ->whereNumber('companyId')->name('customers.show');
});
