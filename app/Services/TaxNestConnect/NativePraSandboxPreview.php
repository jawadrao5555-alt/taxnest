<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\PosTransaction;
use App\Services\PraIntegrationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Read-only internal adapter. The native engine builds the model; this adapter
 * never admits a bill to a reporting lane or exposes the raw provider payload.
 */
final class NativePraSandboxPreview
{
    public function forTransaction(?string $token, int $transactionId): array
    {
        abort_unless(config('taxnest-connect.enabled') === true, 404);
        abort_unless(Schema::hasTable('connect_api_grants'), 503);
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);

        $hash = hash('sha256', $token);
        $initial = DB::table('connect_api_grants')->where('token_hash', $hash)
            ->where('environment', 'sandbox')->where('service', 'pra_eims')->first();
        abort_unless($initial, 401);

        return DB::transaction(function () use ($initial, $hash, $transactionId): array {
            // Match the existing grant rotation/revocation lock order.
            $company = Company::query()->whereKey($initial->company_id)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $initial->id)
                ->where('company_id', $initial->company_id)->where('branch_id', $initial->branch_id)
                ->where('token_hash', $hash)->where('service', 'pra_eims')
                ->where('environment', 'sandbox')->lockForUpdate()->first();
            abort_unless($grant && $company && $company->status === 'approved' && $company->isActive()
                && $company->product_type === 'pos' && $company->pra_environment === 'sandbox', 401);

            abort_unless(DB::table('branches')->where('id', $grant->branch_id)
                ->where('company_id', $company->id)->where('is_active', true)->lockForUpdate()->first(), 401);

            // Do not use a company-wide/default branch, archived record, credit
            // note, or existing reporting attempt as a Connect preview source.
            $bill = PosTransaction::query()->whereKey($transactionId)
                ->where('company_id', $company->id)->where('branch_id', $grant->branch_id)
                ->where('status', 'completed')->where('transaction_type', 'sale')
                ->whereNull('pra_status')->whereNull('pra_invoice_number')->whereNull('submission_hash')
                ->lockForUpdate()->firstOrFail();

            $payload = (new PraIntegrationService($company))->generatePayload($bill);
            if ($payload['Items'] === [] || $payload['TotalBillAmount'] <= 0) {
                throw new HttpException(422, 'No positive reportable lines for preview.');
            }

            return [
                'environment' => 'sandbox',
                'service' => 'pra_eims',
                'status' => 'preview_only',
                'reported' => false,
                'fiscal_number' => null,
                'qr_payload' => null,
                'total_sale_value' => $payload['TotalSaleValue'],
                'total_tax_charged' => $payload['TotalTaxCharged'],
                'total_bill_amount' => $payload['TotalBillAmount'],
                'total_quantity' => $payload['TotalQuantity'],
                'payment_mode' => $payload['PaymentMode'],
                'line_count' => count($payload['Items']),
            ];
        }, 3);
    }
}
