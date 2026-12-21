<?php

use App\Http\Controllers\Api\ConnectFiscalSandboxController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/taxnest-connect-lab-setup.php';

// Keep the legacy fbr_pos grant and its API contract unchanged. Each new
// vendor credential identifies exactly one branch and one sandbox service.
Route::post('admin/companies/{company}/branches/{branch}/connect/sandbox/{service}/credential/{action}',
    [ConnectFiscalSandboxController::class, 'changeGrant'])->whereNumber(['company', 'branch'])
    ->whereIn('service', ['fbr_di', 'pra_eims'])->whereIn('action', ['issue', 'rotate', 'revoke'])
    ->middleware(['admin.auth', 'throttle:12,1,connect-admin'])->name('connect.admin.service-credential');

Route::prefix('api/connect/v1/{service}')->where(['service' => 'fbr_di|pra_eims'])
    ->middleware('throttle:60,1,connect-sandbox-api')->withoutMiddleware($statelessMachine)
    ->controller(ConnectFiscalSandboxController::class)->group(function () {
        Route::post('invoices', 'submit')->name('connect.fiscal.submit');
        Route::get('invoices/recovery', 'recover')->name('connect.fiscal.recover');
    });

Route::get('api/connect/v1/pra_eims/invoices/receipt', [ConnectFiscalSandboxController::class, 'praReceipt'])
    ->middleware('throttle:60,1,connect-sandbox-api')->withoutMiddleware($statelessMachine)
    ->name('connect.fiscal.pra-receipt');


Route::get('api/connect/v1/fbr_di/invoices/receipt', [ConnectFiscalSandboxController::class, 'diReceipt'])
    ->middleware('throttle:60,1,connect-sandbox-api')->withoutMiddleware($statelessMachine)
    ->name('connect.fiscal.di-receipt');

Route::post('api/connect/v1/native-payment-bindings', \App\Http\Controllers\Api\ConnectNativePaymentBindingController::class)
    ->middleware('throttle:12,1,connect-native-payment-bindings')->withoutMiddleware($statelessMachine)
    ->name('connect.fiscal.native-payment-binding');

require __DIR__.'/taxnest-connect-production-di.php';
require __DIR__.'/taxnest-connect-production-ims.php';
require __DIR__.'/taxnest-connect-production-pra.php';

Route::get('api/connect/v1/production/{service}/guide', [\App\Http\Controllers\ConnectProductionOnboardingController::class, 'guide'])
    ->whereIn('service', array_keys(\App\Services\TaxNestConnect\ProductionGrant::LABELS))
    ->middleware('throttle:30,1,connect-production-guide')->withoutMiddleware($statelessMachine)
    ->name('connect.production.guide');
