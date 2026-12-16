<?php

use App\Http\Controllers\ConnectPublicPortalController;
use Illuminate\Support\Facades\Route;

Route::get('/connect', [ConnectPublicPortalController::class, 'index'])->name('connect.public.index');
// This file contains only the fixed read-only client, never project or company data.
Route::get('/connect/tools/production-readonly.mjs', static fn () => response()->download(
    base_path('examples/taxnest-connect-demo/production-readonly.mjs'),
    'production-readonly.mjs',
    ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
))->middleware('throttle:30,1,connect-read-only-tool')->name('connect.public.readonly-client');

Route::post('/connect/access-requests', [ConnectPublicPortalController::class, 'submit'])
    ->middleware('throttle:5,60,connect-developer-interest')->name('connect.public.request');

Route::prefix('admin/connect/access-requests')->name('connect.public.admin.')
    ->middleware(['admin.auth', 'throttle:30,1,connect-developer-interest-review'])->group(function (): void {
        Route::get('/', [ConnectPublicPortalController::class, 'queue'])->name('queue');
        Route::post('{id}/{decision}', [ConnectPublicPortalController::class, 'review'])
            ->whereNumber('id')->whereIn('decision', ['reviewed', 'declined'])->name('review');
    });
