<?php

use App\Http\Controllers\ConnectDeveloperPortalController;
use App\Http\Controllers\ConnectDeveloperReadinessController;
use App\Http\Controllers\ConnectProductionOnboardingController;
use App\Http\Middleware\ConnectDeveloperPreview;
use Illuminate\Support\Facades\Route;

// Preserve DI URLs and bind each additional service to its native panel login.
foreach (['web' => ['auth:web', 'company'], 'health' => ['health.auth'], 'pos' => ['pos.auth']] as $guard => $middleware) {
    $path = $guard === 'web' ? '' : '/'.$guard;
    $name = $guard === 'web' ? '' : $guard.'.';
    Route::prefix('connect/developer/production'.$path)->name('connect.developer.production.'.$name)
        ->middleware([...$middleware, 'throttle:30,1,connect-production-owner'])
        ->controller(ConnectProductionOnboardingController::class)->group(function (): void {
            Route::get('/', 'branches')->name('branches');
            Route::get('{branch}', 'branch')->whereNumber('branch')->name('branch');
            Route::post('{branch}/requests', 'propose')->whereNumber('branch')->name('propose');
            Route::post('{branch}/requests/{id}/withdraw', 'withdraw')->whereNumber('branch')->whereUuid('id')->name('withdraw');
        });
}
Route::prefix('admin/connect/production-keys')->name('connect.developer.production.admin.')
    ->middleware(['admin.auth', 'throttle:30,1,connect-production-review'])
    ->controller(ConnectProductionOnboardingController::class)->group(function (): void {
        Route::get('/', 'queue')->name('queue');
        Route::post('{id}/{decision}', 'review')->whereUuid('id')->whereIn('decision', ['approve', 'decline'])->name('review');
    });

Route::middleware(ConnectDeveloperPreview::class)->group(function (): void {
    Route::get('/connect/developer', ConnectDeveloperPortalController::class)
        ->name('connect.developer.index');
    Route::get('/connect/developer/examples/{example}', [ConnectDeveloperPortalController::class, 'download'])
        ->name('connect.developer.examples.download');
    Route::get('/connect/developer/lab-sandbox', ConnectDeveloperReadinessController::class)
        ->middleware('health.auth')->name('connect.developer.lab-sandbox');
    Route::post('/connect/developer/lab-sandbox/original', [ConnectDeveloperReadinessController::class, 'lookup'])
        ->middleware(['health.auth', 'throttle:30,1,connect-owner-original'])->name('connect.developer.lab-sandbox.original');
});

// Each URL selects its native sign-in guard, never a user-supplied tenant or service.
foreach (['health' => ['health.auth'], 'fbrpos' => ['fbrpos.auth'], 'web' => ['auth:web', 'company'], 'pos' => ['pos.auth']] as $panel => $middleware) {
    Route::prefix("connect/developer/workspace/{$panel}")->name("connect.developer.workspace.{$panel}.")
        ->middleware($middleware)->controller(\App\Http\Controllers\ConnectDeveloperWorkspaceController::class)
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('member', 'member')->middleware('throttle:12,1,connect-dev-member')->name('member');
            Route::post('requests', 'propose')->middleware('throttle:15,1,connect-dev-request')->name('request');
            Route::post('requests/{id}/{decision}', 'decision')->whereUuid('id')->whereIn('decision', ['confirm', 'withdraw'])
                ->middleware('throttle:20,1,connect-dev-owner')->name('decision');
        });
}
Route::prefix('admin/connect/developer-requests')->name('connect.developer.workspace.admin.')
    ->middleware(['admin.auth', 'throttle:30,1,connect-dev-review'])
    ->controller(\App\Http\Controllers\ConnectDeveloperWorkspaceController::class)->group(function (): void {
        Route::get('/', 'queue')->name('index');
        Route::post('{id}/{decision}', 'review')->whereUuid('id')->whereIn('decision', ['approve','decline'])->name('review');
    });

Route::prefix('connect/developer/external')->name('connect.developer.workspace.external.')
    ->controller(\App\Http\Controllers\ConnectExternalDeveloperController::class)->group(function (): void {
        Route::get('/', 'signIn')->name('signin');
        Route::post('code', 'challenge')->middleware('throttle:6,1,connect-external-code')->name('code');
        Route::post('verify', 'verify')->middleware('throttle:10,1,connect-external-verify')->name('verify');
        Route::get('workspace', 'index')->name('index');
        Route::post('requests', 'propose')->middleware('throttle:15,1,connect-external-request')->name('request');
        Route::post('logout', 'logout')->name('logout');
    });
Route::post('admin/connect/developer-requests/invitations/{id}/{decision}',
    [\App\Http\Controllers\ConnectExternalDeveloperController::class, 'review'])
    ->whereUuid('id')->whereIn('decision', ['approve','decline'])->middleware(['admin.auth','throttle:20,1,connect-dev-invite-review'])
    ->name('connect.developer.workspace.admin.invitation');
