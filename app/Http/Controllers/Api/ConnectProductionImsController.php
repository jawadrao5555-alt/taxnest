<?php

namespace App\Http\Controllers\Api;

use App\Services\TaxNestConnect\DeveloperInvoiceDiagnostic;
use App\Services\TaxNestConnect\FrozenInvoiceSource;
use App\Services\TaxNestConnect\ImsReceipt;
use App\Services\TaxNestConnect\ProductionGrant;
use App\Services\TaxNestConnect\ProductionImsDispatch;
use App\Services\TaxNestConnect\UniversalImsPlan;
use DomainException;
use Illuminate\Http\Request;

final class ConnectProductionImsController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function submit(Request $request)
    {
        return ProductionGrant::run($request->bearerToken(), 'fbr_pos', function ($grant) use ($request) {
            abort_unless($request->isJson() && $request->headers->all('x-connect-mode') === ['production-submit']
                && !$request->query->count() && strlen($request->getContent()) <= 262144, 422);
            $payload = DeveloperInvoiceDiagnostic::validatePayload(
                fn () => UniversalImsPlan::normalize($request->json()->all()),
                $request->headers->all('x-connect-diagnostics') === ['1'],
            );
            try {
                [$row, $created] = ProductionImsDispatch::submit($grant, $payload);
            } catch (DomainException) {
                abort(409, 'Check original invoice, enrollment and paid term before proceeding.');
            }

            return response()->json(ImsReceipt::forRecord($row), $created ? 202 : 200, self::HEADERS);
        });
    }

    public function recover(Request $request)
    {
        return $this->read($request, false);
    }

    public function receipt(Request $request)
    {
        return $this->read($request, true);
    }

    private function read(Request $request, bool $receipt)
    {
        return ProductionGrant::run($request->bearerToken(), 'fbr_pos', function ($grant) use ($request, $receipt) {
            $ids = $request->headers->all('x-connect-external-invoice-id');
            abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $ids[0]), 422);
            $row = ProductionImsDispatch::original($grant, $ids[0]);
            abort_unless($row, 404);

            return $receipt
                ? response(ImsReceipt::render($row, FrozenInvoiceSource::read($row)), 200, self::HEADERS)
                : response()->json(DeveloperInvoiceDiagnostic::include(ImsReceipt::forRecord($row),
                    $request->headers->all('x-connect-diagnostics') === ['1']), 200, self::HEADERS);
        });
    }
}
