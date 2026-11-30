<?php

namespace App\Http\Controllers\Api\Lab;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\LabIms\VendorIntake;
use App\Services\LabIms\VendorInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorImsController extends Controller
{
    public function changeGrant(int $company, int $branch, string $action, VendorIntake $intake): JsonResponse
    {
        $intake->available();
        $actor = AdminUser::requireSuperAdministrator();
        $secret = $intake->changeGrant($company, $branch, $action, $actor);

        return $this->response($secret === null
            ? ['status' => 'revoked']
            : ['status' => $action === 'issue' ? 'issued' : 'rotated', 'token' => $secret]);
    }

    public function store(Request $request, VendorIntake $intake): JsonResponse
    {
        $intake->available();
        abort_unless($request->isJson(), 415, 'Send application/json.');
        abort_unless(strlen($request->getContent()) <= 32768, 413, 'Request exceeds 32 KiB.');
        $token = $request->bearerToken();
        $intake->authenticate($token);
        $payload = VendorInvoice::normalize($request->json()->all());

        [$reference, $created] = DB::transaction(function () use ($intake, $token, $payload) {
            // Lock the current credential from here through the insert/commit.
            // Concurrent retries and rotations of this branch serialize.
            $grant = $intake->authenticate($token, lock: true);

            return $intake->record($grant, $payload);
        }, 3);

        return $this->statusResponse($reference, $created ? 201 : 200);
    }

    public function show(Request $request, string $reference, VendorIntake $intake): JsonResponse
    {
        $grant = $intake->authenticate($request->bearerToken());
        abort_unless($intake->referenceExists($grant, $reference), 404);

        return $this->statusResponse($reference);
    }

    private function statusResponse(string $reference, int $code = 200): JsonResponse
    {
        return $this->response([
            'reference' => $reference,
            'status' => 'received_unverified',
            'fiscal_number' => null,
            'qr_payload' => null,
            'acknowledgement' => null,
        ], $code);
    }

    private function response(array $payload, int $code = 200): JsonResponse
    {
        return response()->json($payload, $code)->header('Cache-Control', 'private, no-store');
    }
}
