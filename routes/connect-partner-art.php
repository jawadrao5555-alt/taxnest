<?php

use App\Http\Controllers\TaxNestConnect\PartnerArtController;
use Illuminate\Support\Facades\Route;

Route::prefix('fbr-pos/connect/receipt-branding/partner')->middleware(['fbrpos.auth', 'company.approval', 'throttle:24,1,connect-art-owner'])
    ->name('connect.receipt-brand.')->controller(PartnerArtController::class)->group(function () {
        Route::get('/', 'owner')->name('partner-owner');
        Route::post('/{action}', 'owner')->whereIn('action', ['grant', 'revoke'])->name('partner-change');
    });
Route::prefix('franchise/connect/reseller/artwork')->middleware(['franchise.auth', 'throttle:24,1,connect-art-partner'])
    ->name('connect.reseller.art.')->controller(PartnerArtController::class)->group(function () {
        Route::get('/', 'partner')->name('index');
        Route::get('/{delegation}', 'partner')->whereUuid('delegation')->name('form');
        Route::post('/{delegation}', 'partner')->whereUuid('delegation')->name('submit');
    });
