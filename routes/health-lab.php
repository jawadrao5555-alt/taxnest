<?php

use App\Http\Controllers\Health\HealthLabCatalogueController;
use App\Http\Controllers\Health\HealthLabCollectionCentreController;
use App\Http\Controllers\Health\HealthLabOperationsController;
use App\Http\Controllers\Health\HealthLabOrderController;
use App\Http\Controllers\Health\HealthLabPanelController;
use App\Http\Controllers\Health\LabImsReceiptController;
use App\Http\Controllers\Health\LabTransferController;
use App\Http\Controllers\Health\LabWorkspaceController;
use App\Http\Middleware\HealthSubscriptionLock;
use Illuminate\Support\Facades\Route;

Route::get('/lab/costs', [HealthLabOperationsController::class, 'costs'])
    ->middleware(['health.module:lab', 'health.can:lab.costing.view'])->name('health.lab.costs');

Route::middleware(['health.module:lab', 'health.can:lab.view'])->group(function () {
    Route::get('/lab', [LabWorkspaceController::class, 'index'])->name('health.lab');
    Route::post('/lab/layout', [LabWorkspaceController::class, 'saveLayout'])->name('health.lab.layout');

    Route::prefix('lab')->name('health.lab.')->group(function () {
        Route::middleware('health.can:billing.view')->group(function () {
            Route::get('/ims-receipts', [LabImsReceiptController::class, 'index'])->name('ims-receipts');
            Route::get('/ims-receipts/{reference}', [LabImsReceiptController::class, 'show'])
                ->whereUuid('reference')->name('ims-receipts.show');
        });
        Route::get('/transfer', [LabTransferController::class, 'show'])->name('transfer');
        Route::post('/transfer', [LabTransferController::class, 'submit'])->name('transfer.submit');

        Route::middleware('health.can:lab.operations.view')->group(function () {
            Route::get('/operations', [HealthLabOperationsController::class, 'index'])->name('operations');
            Route::get('/operations/export', [HealthLabOperationsController::class, 'export'])->name('operations.export');
        });

        Route::middleware('health.can:lab.catalogue.manage')->group(function () {
            Route::post('/transfer/inactive-test', [LabTransferController::class, 'catalogue'])->name('transfer.catalogue');
            Route::get('/collection-centres', [HealthLabCollectionCentreController::class, 'index'])->name('collection-centres');
            Route::post('/collection-centres', [HealthLabCollectionCentreController::class, 'store'])->name('collection-centres.store');
            Route::get('/collection-centres/{centre}/edit', [HealthLabCollectionCentreController::class, 'edit'])->whereNumber('centre')->name('collection-centres.edit');
            Route::patch('/collection-centres/{centre}', [HealthLabCollectionCentreController::class, 'update'])->whereNumber('centre')->name('collection-centres.update');
            Route::get('/panels', [HealthLabPanelController::class, 'index'])->name('panels');
            Route::post('/panels', [HealthLabPanelController::class, 'store'])->name('panels.store');
            Route::get('/panels/{panel}/edit', [HealthLabPanelController::class, 'edit'])->whereNumber('panel')->name('panels.edit');
            Route::patch('/panels/{panel}', [HealthLabPanelController::class, 'update'])->whereNumber('panel')->name('panels.update');
            Route::get('/catalogue', [HealthLabCatalogueController::class, 'index'])->name('catalogue');
            Route::post('/catalogue', [HealthLabCatalogueController::class, 'store'])->name('catalogue.store');
            Route::get('/catalogue/{test}/edit', [HealthLabCatalogueController::class, 'edit'])->whereNumber('test')->name('catalogue.edit');
            Route::patch('/catalogue/{test}', [HealthLabCatalogueController::class, 'update'])->whereNumber('test')->name('catalogue.update');
        });

        Route::middleware('health.can:lab.orders.manage')->group(function () {
            Route::get('/orders/create', [HealthLabOrderController::class, 'create'])->name('orders.create');
            Route::post('/orders', [HealthLabOrderController::class, 'store'])->name('orders.store');
        });

        Route::get('/orders/{order}', [HealthLabOrderController::class, 'show'])->whereNumber('order')->name('orders.show');
        Route::get('/orders/{order}/report', [HealthLabOrderController::class, 'report'])
            ->whereNumber('order')->middleware('health.can:lab.report')->name('orders.report');
        Route::post('/orders/{order}/report-preset', [HealthLabOrderController::class, 'saveReportPreset'])
            ->whereNumber('order')->middleware(['health.can:lab.report', 'health.can:lab.catalogue.manage', HealthSubscriptionLock::class])
            ->name('orders.report-preset');

        Route::post('/orders/{order}/billing', [HealthLabOrderController::class, 'sendFeesToBilling'])
            ->whereNumber('order')->middleware(['health.module:accounts', 'health.can:billing.charge', HealthSubscriptionLock::class])
            ->name('orders.billing');

        Route::prefix('orders/{order}/items/{item}')->where(['order' => '[0-9]+', 'item' => '[0-9]+'])->group(function () {
            Route::get('/specimens/{specimen}/label', [HealthLabOrderController::class, 'label'])
                ->whereNumber('specimen')->middleware('health.can:lab.collect')->name('orders.label');
            Route::post('/collect', [HealthLabOrderController::class, 'collect'])
                ->middleware('health.can:lab.collect')->name('orders.collect');
            Route::post('/transport', [HealthLabOrderController::class, 'transport'])
                ->middleware('health.can:lab.collect')->name('orders.transport');
            Route::post('/reject', [HealthLabOrderController::class, 'reject'])
                ->middleware('health.can:lab.collect')->name('orders.reject');
            Route::post('/result', [HealthLabOrderController::class, 'result'])
                ->middleware('health.can:lab.result')->name('orders.result');
            Route::post('/verify', [HealthLabOrderController::class, 'verify'])
                ->middleware('health.can:lab.verify')->name('orders.verify');
            Route::post('/formula', [HealthLabOrderController::class, 'calculateFormula'])
                ->middleware('health.can:lab.result')->name('orders.formula');
            Route::post('/critical-acknowledgement', [HealthLabOrderController::class, 'acknowledgeCritical'])
                ->middleware('health.can:lab.verify')->name('orders.critical-acknowledgement');
        });
    });
});
