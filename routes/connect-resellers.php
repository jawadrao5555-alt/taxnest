<?php

use App\Http\Controllers\Franchise\ConnectResellerController as Reseller;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/connect/resellers')->name('connect.reseller.')->middleware(['admin.auth', 'throttle:60,1,connect-reseller-admin'])->group(function () {
    Route::get('/', [Reseller::class, 'adminIndex'])->name('admin');
    Route::get('/{franchise}', [Reseller::class, 'adminShow'])->whereNumber('franchise')->name('manage');
    Route::post('/{franchise}/profile/{action}', [Reseller::class, 'transition'])->whereNumber('franchise')
        ->whereIn('action', ['invite', 'approve', 'revoke'])->name('transition');
    Route::post('/{franchise}/companies/{company}/{action}', [Reseller::class, 'permission'])
        ->whereNumber('franchise')->whereNumber('company')->whereIn('action', ['grant', 'revoke'])->name('permission');
});
Route::prefix('franchise/connect/reseller')->name('connect.reseller.')->middleware(['franchise.auth', 'throttle:60,1,connect-reseller-franchise'])->group(function () {
    Route::get('/', [Reseller::class, 'portal'])->name('portal');
    Route::post('/accept', [Reseller::class, 'accept'])->name('accept');
    Route::get('/companies/{company}', [Reseller::class, 'customer'])->whereNumber('company')->name('customer');
});
