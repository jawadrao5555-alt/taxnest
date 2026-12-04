<?php

use App\Http\Controllers\ConnectReceiptBrandController;
use App\Http\Middleware\SchoolErpAccess;
use App\Http\Middleware\SchoolWorkspace;
use App\Support\SchoolErpPanel;
use Illuminate\Support\Facades\Route;

foreach (['health' => 'health', 'fbr-pos' => 'fbrpos', 'pos' => 'pos', 'company' => 'web'] as $prefix => $guard) {
    $middleware = $guard === 'web' ? ['auth:web', 'company', 'rate_limit_company', 'company.approval', 'role:company_admin']
        : [$guard.'.auth', 'company.approval'];
    if ($guard === 'health') {
        $middleware[] = 'health.can:billing.manage';
    }
    if ($guard === 'fbrpos') {
        $middleware[] = SchoolWorkspace::class;
    }
    Route::prefix($prefix.'/connect/receipt-branding')->middleware([...$middleware, 'throttle:24,1'])
        ->name('connect.receipt-brand.'.$guard.'.')->controller(ConnectReceiptBrandController::class)->group(function () use ($guard) {
            Route::get('/', 'owner')->defaults('panel', $guard)->name('owner');
            Route::post('/', 'owner')->defaults('panel', $guard)->name('stage');
        });
}

Route::prefix(SchoolErpPanel::PREFIX.'/connect/campuses/{campus}/receipt-branding')
    ->whereNumber('campus')->middleware([SchoolErpAccess::class, 'throttle:24,1'])
    ->name('connect.receipt-brand.schoolerp.')->controller(ConnectReceiptBrandController::class)->group(function () {
        Route::get('/', 'schoolCampus')->name('owner');
        Route::post('/', 'schoolCampus')->name('stage');
    });

Route::prefix('admin/companies/{company}/branches/{branch}/connect/receipt-branding')
    ->whereNumber(['company', 'branch'])->middleware(['admin.auth', 'throttle:30,1'])
    ->name('connect.receipt-brand.admin.')->controller(ConnectReceiptBrandController::class)->group(function () {
        Route::get('/', 'admin')->name('review');
        Route::post('/{version}/{decision}', 'admin')->whereUuid('version')->whereIn('decision', ['approve', 'reject', 'retire'])->name('decide');
    });
