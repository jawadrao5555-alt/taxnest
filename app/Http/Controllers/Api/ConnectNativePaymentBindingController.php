<?php

namespace App\Http\Controllers\Api;

use App\Services\TaxNestConnect\SandboxIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConnectNativePaymentBindingController
{
    public function __invoke(Request $request, SandboxIntake $api): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1024, 413);
        abort_if($request->query->count() || $request->cookies->count() || $request->headers->has('cookie'), 400);

        return response()->json($api->reserveNativePayment($request->bearerToken(), $request->json()->all()))
            ->header('Cache-Control', 'private, no-store');
    }
}
