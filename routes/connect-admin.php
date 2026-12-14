<?php

use App\Http\Controllers\SaasAdmin\ConnectOverviewController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/taxnest-connect', ConnectOverviewController::class)
    ->middleware(['admin.auth', 'throttle:30,1'])
    ->name('saas.admin.connect-overview');

Route::prefix('admin/connect/billing/companies/{company}/quote-workspace')
    ->middleware(['admin.auth', 'throttle:30,1'])->whereNumber('company')
    ->name('admin.connect.billing.quotes.')
    ->controller(\App\Http\Controllers\TaxNestConnect\QuoteController::class)->group(function () {
        Route::get('/', 'manage')->name('manage');
        Route::post('/', 'saveFromForm')->name('save-form');
    });
