<?php

use App\Http\Controllers\Api\ConnectProductionDiController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/connect/v1/production/fbr_di')->name('connect.production-di.')
    ->middleware('throttle:60,1,connect-production-di')->withoutMiddleware($statelessMachine)
    ->controller(ConnectProductionDiController::class)->group(function () {
        Route::post('invoices', 'submit')->name('submit');
        Route::get('capabilities', 'capabilities')->name('capabilities');
        Route::get('invoices/recovery', 'recover')->name('recover');
    });
