<?php

use App\Http\Controllers\Api\ConnectProductionImsController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/connect/v1/production/fbr_pos/invoices')->name('connect.production-ims.')
    ->middleware('throttle:60,1,connect-production-ims')->withoutMiddleware($statelessMachine)
    ->controller(ConnectProductionImsController::class)->group(function () {
        Route::post('/', 'submit')->name('submit');
        Route::get('recovery', 'recover')->name('recover');
        Route::get('receipt', 'receipt')->name('receipt');
    });
