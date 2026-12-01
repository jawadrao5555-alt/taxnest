<?php

use App\Http\Controllers\ConnectDeveloperPortalController;
use Illuminate\Support\Facades\Route;

Route::get('/connect/developer', ConnectDeveloperPortalController::class)
    ->name('connect.developer.index');
