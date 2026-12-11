<?php

use App\Http\Controllers\TaxNestConnect\QuoteController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/connect/billing/companies/{company}')
    ->name('admin.connect.billing.')
    ->middleware(['admin.auth', 'throttle:30,1'])
    ->where(['company' => '[0-9]+'])
    ->group(function () {
        Route::get('quotes', [QuoteController::class, 'index'])->name('quotes.index');
        Route::get('quotes/{reference}/preflight', [QuoteController::class, 'preflight'])
            ->whereUuid('reference')->name('quotes.preflight');
        Route::post('quotes', [QuoteController::class, 'store'])->name('quotes.store');
    });
