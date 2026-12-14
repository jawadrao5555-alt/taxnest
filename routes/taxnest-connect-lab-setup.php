<?php

use App\Http\Controllers\ConnectLabSetupController;
use Illuminate\Support\Facades\Route;

// Health actions retain session authentication and CSRF. The device heartbeat
// is stateless and accepts only the short-lived credential minted by setup.
Route::prefix('connect/developer/lab-sandbox/setup')
    ->middleware(['health.auth', 'company.approval', 'throttle:12,1,connect-lab-setup'])
    ->controller(ConnectLabSetupController::class)->group(function () {
        Route::get('/', 'index')->name('connect.lab-setup.index');
        foreach (['begin', 'confirm', 'revoke'] as $action) {
            Route::post($action, $action)->name('connect.lab-setup.'.$action);
        }
    });

Route::post('api/connect/v1/lab-setup/heartbeat', [ConnectLabSetupController::class, 'heartbeat'])
    ->middleware('throttle:30,1,connect-lab-heartbeat')->withoutMiddleware($statelessMachine)
    ->name('connect.lab-setup.heartbeat');
