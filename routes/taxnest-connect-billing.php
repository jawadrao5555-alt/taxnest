<?php

use App\Http\Controllers\TaxNestConnect\PurchaseController;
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
        Route::get('quotes/{reference}/review', [PurchaseController::class, 'reviewScreen'])
            ->whereUuid('reference')->name('proof.show');
        Route::get('quotes/{reference}/proof', [PurchaseController::class, 'evidence'])
            ->whereUuid('reference')->name('proof.download');
        Route::post('quotes/{reference}/review', [PurchaseController::class, 'review'])
            ->whereUuid('reference')->name('proof.review');
        Route::post('quotes/{reference}/usage-invoices', [PurchaseController::class, 'issueUsage'])
            ->whereUuid('reference')->name('usage.issue');
        Route::post('quotes/{reference}/usage-settlements', [PurchaseController::class, 'settle'])
            ->whereUuid('reference')->name('usage.settle');
        Route::get('quotes/{reference}/usage-settlements/{document}', [PurchaseController::class, 'settlementEvidence'])
            ->whereUuid('reference')->where('document', 'CON-USG-[A-F0-9-]{36}')->name('usage.evidence');
        Route::post('quotes/{reference}/adjustments', [PurchaseController::class, 'adjust'])
            ->whereUuid('reference')->name('adjustments.store');
        Route::post('quotes', [QuoteController::class, 'store'])->name('quotes.store');
    });

// The panel's own middleware enforces its login and workspace restrictions.
// Only the guard assigned by this route registration may supply the company.
foreach ([
    'web' => ['di', ['auth', 'company', 'company.approval']],
    'pos' => ['pos', ['pos.auth', 'company.approval']],
    'fbrpos' => ['fbr-pos', ['fbrpos.auth', 'company.approval', \App\Http\Middleware\SchoolWorkspace::class]],
    'health' => ['health', ['health.auth', 'company.approval', 'health.can:billing.manage']],
    'schoolerp' => [\App\Support\SchoolErpPanel::PREFIX, [\App\Http\Middleware\SchoolErpAccess::class]],
] as $guard => [$prefix, $middleware]) {
    Route::prefix($prefix.'/connect/billing/quotes')->name($guard.'.connect.purchase.')
        ->middleware([...$middleware, 'throttle:12,1'])->group(function () {
            Route::get('documents/{kind}/{record}', [\App\Http\Controllers\SubscriptionDocumentController::class, 'companyConnectDocument'])
                ->whereIn('kind', ['invoice', 'receipt'])->whereNumber('record')->name('document');
            Route::get('/', [PurchaseController::class, 'index'])->name('index');
            Route::get('{reference}', [PurchaseController::class, 'customer'])->whereUuid('reference')->name('show');
            Route::post('{reference}/proof', [PurchaseController::class, 'submit'])->whereUuid('reference')->name('proof');
        });
}
