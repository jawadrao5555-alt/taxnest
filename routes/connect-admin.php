<?php

use App\Http\Controllers\SaasAdmin\ConnectOverviewController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/taxnest-connect', ConnectOverviewController::class)
    ->middleware(['admin.auth', 'throttle:30,1'])
    ->name('saas.admin.connect-overview');
