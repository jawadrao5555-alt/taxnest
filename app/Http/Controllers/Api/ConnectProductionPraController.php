<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\DeveloperInvoiceDiagnostic;
use App\Services\TaxNestConnect\ProductionPraDispatch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConnectProductionPraController extends Controller
{
    public function submit(Request $request, ProductionPraDispatch $pra): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 32768, 413);
        abort_unless(!$request->query->count() && $request->headers->all('x-connect-mode') === ['production-submit'], 422);
        try {
            return $this->json($pra->submit($request->bearerToken(), $request->json()->all(),
                $request->headers->all('x-connect-diagnostics') === ['1']));
        } catch (DomainException) {
            abort(409, 'Invoice or paid admission conflict.');
        }
    }

    public function recover(Request $request, ProductionPraDispatch $pra): JsonResponse
    {
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $ids[0]), 422);

        return $this->json(DeveloperInvoiceDiagnostic::include($pra->recover($request->bearerToken(), $ids[0]),
            $request->headers->all('x-connect-diagnostics') === ['1']));
    }

    private function json(array $result): JsonResponse
    {
        return response()->json($result, $result['status'] === 'verification_pending' ? 202 : 200)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
