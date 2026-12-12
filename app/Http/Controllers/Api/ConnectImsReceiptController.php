<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\SandboxIntake;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectImsReceiptController extends Controller
{
    public function __invoke(Request $request, SandboxIntake $intake): Response
    {
        abort_if($request->query() !== [], 422);
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && is_string($ids[0]), 422);
        return response($intake->receiptHtml($request->bearerToken(), $ids[0]), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }
}
