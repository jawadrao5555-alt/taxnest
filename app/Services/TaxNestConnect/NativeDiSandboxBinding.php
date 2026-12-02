<?php

namespace App\Services\TaxNestConnect;

use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Internal, no-dispatch foundation. Only pass an identity derived from an
 * authorized grant. This neither creates a native draft nor authorizes its use.
 */
final class NativeDiSandboxBinding
{
    public const SOURCE = 'connect_di';

    public static function nativeReference(InvoiceIdentity $identity): string
    {
        return 'connect-di:'.$identity->key();
    }

    /** Allow an exact replay, but never update either side of an existing binding. */
    public function bind(InvoiceIdentity $identity, int $nativeInvoiceId): void
    {
        if ($identity->service !== 'fbr_di' || $identity->environment !== 'sandbox' || $nativeInvoiceId < 1) {
            throw new DomainException('Native DI binding requires an authorized sandbox DI identity.');
        }

        DB::transaction(function () use ($identity, $nativeInvoiceId): void {
            // Serializes claims for both sides of a company-local binding.
            $company = DB::table('companies')->where('id', $identity->companyId)->lockForUpdate()->first();
            if ($company?->fbr_environment !== 'sandbox' || ! DB::table('branches')
                ->where('id', $identity->branchId)->where('company_id', $identity->companyId)
                ->where('is_active', true)->exists()) {
                throw new DomainException('Native DI sandbox configuration does not match the authorized scope.');
            }

            $inbox = DB::table('connect_invoice_inbox')
                ->where('identity_hash', $identity->key())
                ->where('company_id', $identity->companyId)
                ->where('branch_id', $identity->branchId)
                ->where('environment', 'sandbox')
                ->where('service', 'fbr_di')
                ->lockForUpdate()->first();

            $invoice = Invoice::withoutGlobalScopes()->whereKey($nativeInvoiceId)
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->lockForUpdate()->first();

            if ($inbox === null || $invoice === null
                || $invoice->source !== self::SOURCE
                || $invoice->client_reference !== self::nativeReference($identity)
                || $invoice->fiscal_submission_environment !== 'sandbox'
                || ! is_string($invoice->di_api_request_hash)
                || ! $this->matchesOriginalPayload($identity, $inbox)
                || ! hash_equals($inbox->payload_hash, $invoice->di_api_request_hash)) {
                throw new DomainException('Native DI draft does not match the original Connect invoice.');
            }

            $link = DB::table('connect_di_links')->where('inbox_id', $inbox->id)->first();
            if ($link !== null && (int) $link->native_invoice_id === $nativeInvoiceId) {
                return;
            }
            if ($link !== null || DB::table('connect_di_links')->where('native_invoice_id', $nativeInvoiceId)->exists()) {
                throw new DomainException('Native DI invoice correlation cannot be rebound.');
            }
            if ($inbox->status !== 'received'
                || (bool) $inbox->dispatch_intended
                || $invoice->status !== 'draft'
                || ! in_array($invoice->fiscal_submission_state, [null, DiFiscalSubmissionState::DRAFT], true)
                || $invoice->is_fbr_processing || $invoice->submitted_at !== null
                || $invoice->fbr_invoice_number !== null || $invoice->fbr_invoice_id !== null) {
                throw new DomainException('Only an undispatched sandbox draft can be bound.');
            }

            DB::table('connect_di_links')->insert([
                'inbox_id' => $inbox->id,
                'native_invoice_id' => $nativeInvoiceId,
                'created_at' => now(),
            ]);
        }, 3);
    }

    private function matchesOriginalPayload(InvoiceIdentity $identity, object $inbox): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);

            return is_array($payload)
                && ($payload['external_invoice_id'] ?? null) === $identity->sourceInvoiceId
                && hash_equals($inbox->payload_hash, InvoiceIdentity::digest($payload));
        } catch (DecryptException | InvalidArgumentException | JsonException) {
            return false;
        }
    }
}
