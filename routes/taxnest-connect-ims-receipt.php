<?php

use App\Http\Controllers\Api\ConnectImsReceiptController;
use Illuminate\Support\Facades\Route;

Route::get('api/connect/v1/fbr_pos/invoices/receipt', ConnectImsReceiptController::class)
    ->middleware('throttle:60,1,connect-sandbox-api')->withoutMiddleware($statelessMachine)
    ->name('connect.fiscal.ims-receipt');
