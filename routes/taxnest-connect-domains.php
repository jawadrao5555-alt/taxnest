<?php

use App\Http\Controllers\TaxNestConnect\CustomDomainController;
use App\Http\Controllers\TaxNestConnect\CustomDomainReceiptController;
use App\Http\Middleware\SchoolErpAccess;
use App\Http\Middleware\SchoolWorkspace;
use App\Support\SchoolErpPanel;
use Illuminate\Support\Facades\Route;

foreach ([
    'admin' => ['admin/taxnest-connect/companies/{company}', ['admin.auth']],
    'web' => ['di/connect', ['auth', 'company', 'company.approval']],
    'pos' => ['pos/connect', ['pos.auth', 'company.approval']],
    'fbrpos' => ['fbr-pos/connect', ['fbrpos.auth', 'company.approval', SchoolWorkspace::class]],
    'health' => ['health/connect', ['health.auth', 'company.approval', 'health.can:billing.manage']],
    'schoolerp' => [SchoolErpPanel::PREFIX.'/connect', [SchoolErpAccess::class]],
] as $guard => [$prefix, $middleware]) {
    Route::prefix($prefix.'/branches/{branch}/domains')->name($guard.'.connect.domains.')
        ->where(['company' => '[0-9]+', 'branch' => '[0-9]+', 'domain' => '[0-9]+'])
        ->middleware([...$middleware, 'throttle:20,1,connect-domain-control'])->controller(CustomDomainController::class)
        ->group(function () use ($guard) {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'issue')->name('issue');
            Route::post('{domain}/rotate', 'rotate')->name('rotate');
            Route::post('{domain}/revoke', 'revoke')->name('revoke');
            if ($guard === 'admin') {
                Route::post('{domain}/verify', 'verify')->middleware('throttle:6,1,connect-domain-dns')->name('verify');
            }
        });
}

Route::prefix('api/connect/v1/{service}/custom-domain')->whereIn('service', ['fbr_pos', 'fbr_di', 'pra_eims'])
    ->middleware('throttle:60,1,connect-custom-domain-receipt')->withoutMiddleware($statelessMachine)
    ->controller(CustomDomainReceiptController::class)->group(function () {
        Route::post('receipt-proof', 'issue')->name('connect.fiscal.domain-receipt-proof');
        Route::get('receipt', 'read')->name('connect.fiscal.domain-receipt');
    });
