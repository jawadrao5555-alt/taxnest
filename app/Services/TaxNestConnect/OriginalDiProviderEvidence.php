<?php

namespace App\Services\TaxNestConnect;

use App\Models\FbrLog;
use App\Models\Invoice;
use App\Services\FbrService;
use App\Services\IntegrityHashService;

/** Verify the existing native outbound hash and retained regulator reply without sending or updating anything. */
final class OriginalDiProviderEvidence
{
    public static function matches(Invoice $native): bool
    {
        // The local status alone cannot post a charge. Require the retained
        // success from the native client for this exact production invoice.
        $logs = FbrLog::where('invoice_id', $native->id)->where('status', 'success')
            ->where('environment_used', 'production')->lockForUpdate()->limit(2)->get();
        if ($logs->count() !== 1 || $logs[0]->failure_type || $logs[0]->failure_category
            || ($native->qr_data !== null && $native->qr_data !== $native->fbr_invoice_number)
            || ! is_string($native->fiscal_payload_hash) || ! is_string($native->integrity_hash)) {
            return false;
        }
        $native->setRelation('items', $native->items()->orderBy('id')->lockForUpdate()->get());
        if (! hash_equals($native->integrity_hash, IntegrityHashService::generate($native))) {
            return false;
        }
        $native->load('company');
        if (! $native->company) {
            return false;
        }
        $native->company->setAttribute('fbr_environment', 'production');
        try {
            $payload = app(FbrService::class)->buildPayload($native, true);
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $request = json_decode($logs[0]->request_payload, true, flags: JSON_THROW_ON_ERROR);
            $response = json_decode($logs[0]->response_payload, true, flags: JSON_THROW_ON_ERROR);

            return ! empty($payload['items'])
                && DiSandboxDispatch::issuedReference($native->fbr_invoice_number, [$payload['sellerNTNCNIC'] ?? null,
                    $payload['buyerNTNCNIC'] ?? null, $payload['invoiceRefNo'] ?? null])
                && ! Invoice::withoutGlobalScopes()->where('company_id', $native->company_id)->where('id', '!=', $native->id)
                    ->where(fn ($q) => $q->where('fiscal_submission_environment', 'production')->orWhere('fbr_status', 'production'))
                    ->where(fn ($q) => $q->whereRaw('UPPER(fbr_invoice_number) = ?', [strtoupper($native->fbr_invoice_number)])
                        ->orWhereRaw('UPPER(fbr_invoice_id) = ?', [strtoupper($native->fbr_invoice_number)]))
                    ->lockForUpdate()->first(['id'])
                && hash_equals($native->fiscal_payload_hash, hash('sha256', json_encode($payload, $flags | JSON_PRESERVE_ZERO_FRACTION)))
                && ($request['redacted'] ?? null) === true
                && ($request['payload_sha256'] ?? null) === hash('sha256', json_encode($payload, $flags))
                && ($response['redacted'] ?? null) === true && is_string($response['response_sha256'] ?? null)
                && preg_match('/\A[a-f0-9]{64}\z/', $response['response_sha256']) === 1
                && empty($response['validation_error_code']) && empty($response['errors'])
                && ! in_array(strtolower((string) ($response['validation_status'] ?? '')), ['invalid', 'failed', 'rejected'], true)
                && (! isset($response['validation_status_code']) || (string) $response['validation_status_code'] === '00')
                && ($response['invoiceNumber'] ?? null) === $native->fbr_invoice_number;
        } catch (\JsonException|\TypeError) {
            return false;
        }
    }
}
