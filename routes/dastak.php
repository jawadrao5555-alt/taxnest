<?php

use App\Http\Controllers\Hr\DastakSyncController;
use Illuminate\Support\Facades\Route;

// Stateless worker endpoint, deliberately outside the browser and HR session group.
Route::post('hr/dastak/v1/sync', DastakSyncController::class)
    ->middleware('throttle:120,1,dastak')->name('hr.dastak.sync');
