<?php

namespace App\Http\Controllers\Api\Lab;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\LabIms\VendorIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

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
        $payload = $this->validatedPayload($request);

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

    private function validatedPayload(Request $request): array
    {
        $input = $request->json()->all();
        $keys = ['external_invoice_id', 'issued_at', 'currency', 'lines', 'subtotal', 'discount_amount',
            'tax_amount', 'invoice_total', 'received_amount'];
        abort_unless(count($input) === count($keys) && array_diff(array_keys($input), $keys) === [], 422, 'Submit only the documented finalized invoice fields.');
        $money = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{2}\z/'];
        $identifier = ['required', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,64}\z/'];
        $validated = Validator::make($input, [
            'external_invoice_id' => $identifier,
            'issued_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'currency' => ['required', 'in:PKR'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array:service_code,quantity,unit_price,discount_amount,tax_amount,line_total'],
            'lines.*.service_code' => $identifier,
            'lines.*.quantity' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,4})\.[0-9]{3}\z/'],
            'lines.*.unit_price' => $money,
            'lines.*.discount_amount' => $money,
            'lines.*.tax_amount' => $money,
            'lines.*.line_total' => $money,
            'subtotal' => $money,
            'discount_amount' => $money,
            'tax_amount' => $money,
            'invoice_total' => $money,
            'received_amount' => $money,
        ])->validate();

        $scaled = static fn (string $value): int => (int) str_replace('.', '', $value);
        $subtotal = $discountTotal = $taxTotal = $invoiceTotal = 0;
        $lines = [];
        foreach ($validated['lines'] as $line) {
            $quantity = $scaled($line['quantity']);
            $unitPrice = $scaled($line['unit_price']);
            // Three decimal places for quantity, two for PKR. Round half up
            // once at the line subtotal; no floating-point money arithmetic.
            $base = intdiv(($quantity * $unitPrice) + 500, 1000);
            $discount = $scaled($line['discount_amount']);
            $tax = $scaled($line['tax_amount']);
            $net = $scaled($line['line_total']);
            abort_unless($quantity > 0 && $discount <= $base && $net === $base - $discount + $tax, 422,
                'Invoice line quantity, discount, or total is inconsistent.');
            $subtotal += $base;
            $discountTotal += $discount;
            $taxTotal += $tax;
            $invoiceTotal += $net;
            $lines[] = [
                'service_code' => $line['service_code'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'discount_amount' => $line['discount_amount'],
                'tax_amount' => $line['tax_amount'],
                'line_total' => $line['line_total'],
            ];
        }
        abort_unless(
            $subtotal === $scaled($validated['subtotal']) && $discountTotal === $scaled($validated['discount_amount'])
            && $taxTotal === $scaled($validated['tax_amount']) && $invoiceTotal === $scaled($validated['invoice_total'])
            && $scaled($validated['received_amount']) <= $invoiceTotal,
            422, 'Invoice totals or received amount are inconsistent.',
        );

        return [
            'external_invoice_id' => $validated['external_invoice_id'],
            'issued_at' => $validated['issued_at'],
            'currency' => $validated['currency'],
            'lines' => $lines,
            'subtotal' => $validated['subtotal'],
            'discount_amount' => $validated['discount_amount'],
            'tax_amount' => $validated['tax_amount'],
            'invoice_total' => $validated['invoice_total'],
            'received_amount' => $validated['received_amount'],
        ];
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
