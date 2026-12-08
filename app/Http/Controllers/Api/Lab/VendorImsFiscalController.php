<?php

namespace App\Http\Controllers\Api\Lab;

use App\Http\Controllers\Controller;
use App\Services\LabIms\VendorFiscal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendorImsFiscalController extends Controller
{
    public function changeGrant(int $company, int $branch, string $environment, string $action, VendorFiscal $fiscal): JsonResponse
    {
        $secret = $fiscal->credential($company, $branch, $environment, $action);

        return $this->response($secret === null
            ? ['status' => 'revoked']
            : ['status' => $action === 'issue' ? 'issued' : 'rotated', 'token' => $secret, 'environment' => $environment]);
    }

    public function store(Request $request, VendorFiscal $fiscal): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'Send application/json.');
        abort_unless(strlen($request->getContent()) <= 32768, 413, 'Request exceeds 32 KiB.');
        [$record, $created] = $fiscal->submit($request->bearerToken() ?? '', $request->json()->all());

        return $this->response($record, $created ? 202 : 200);
    }

    public function show(Request $request, string $reference, VendorFiscal $fiscal): JsonResponse
    {
        return $this->response($fiscal->lookup($request->bearerToken(), $reference));
    }

    private function response(array $payload, int $code = 200): JsonResponse
    {
        return response()->json($payload, $code)->header('Cache-Control', 'private, no-store');
    }
}
