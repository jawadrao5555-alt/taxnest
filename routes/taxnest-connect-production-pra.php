<?php

use App\Http\Controllers\Api\ConnectProductionPraController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/connect/v1/production/pra_eims')->name('connect.production-pra.')
    ->middleware('throttle:60,1,connect-production-pra')->withoutMiddleware($statelessMachine)
    ->controller(ConnectProductionPraController::class)->group(function () {
        Route::post('invoices', 'submit')->name('submit');
        Route::get('invoices/recovery', 'recover')->name('recover');
    });
