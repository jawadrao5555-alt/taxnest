<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\SandboxIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TaxNestConnectController extends Controller
{
    public function store(Request $request, SandboxIntake $intake): JsonResponse
    {
        abort_unless(config('taxnest-connect.enabled') === true, 404);
        abort_unless($request->isJson(), 415);
        abort_unless(strlen($request->getContent()) <= 32768, 413);
        return response()->json($intake->submit($request->bearerToken(), $request->json()->all()), 202)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $reference, SandboxIntake $intake): JsonResponse
    {
        return response()->json($intake->lookup($request->bearerToken(), $reference))
            ->header('Cache-Control', 'private, no-store');
    }
}
